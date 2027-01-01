<?php
declare(strict_types=1);

/**
 * SSRF guard for outbound requests made on behalf of a user-supplied URL.
 *
 * Every URL is checked before a connection is opened and again for each
 * redirect hop. The host is resolved here, every resolved address must be
 * public, and the connection is pinned to the vetted address (CURLOPT_RESOLVE),
 * so a second DNS answer (DNS rebinding) cannot redirect the request inward.
 *
 * Licensed under the GNU AGPL v3 (same as the rest of Full-Text RSS).
 *
 * @phpstan-type Target array{url: string, host: string, port: int, ip: string, ips: non-empty-list<string>}
 */
final class SafeHttpUrl
{
	private const array ALLOWED_SCHEMES = array('http', 'https');
	private const array DEFAULT_PORTS = array('http' => 80, 'https' => 443);
	private const array ALLOWED_PORTS = array(80, 443, 8080, 8443);

	// Test-only seams: never set in production; see tests/bootstrap.php.
	/** @var ?list<string> host:port, at 127.0.0.1 */
	public static ?array $testAllowedHosts = null;
	/** @var ?array<string, list<string>> addresses by host:port */
	public static ?array $testHostIpMap = null;
	/** @var (Closure(string): mixed)|null */
	public static ?Closure $dnsResolver = null;

	/** @return Target|false */
	private static function resolveForTest(string $url): array|false
	{
		$parts = parse_url($url);
		if ($parts === false || !isset($parts['host'], $parts['port'])) return false;
		$host = strtolower($parts['host']);
		$port = $parts['port'];
		$key = $host.':'.$port;
		if (isset(self::$testHostIpMap[$key])) {
			$ips = self::$testHostIpMap[$key];
			if ($ips === array()) return false;
			return array('url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'ips' => $ips);
		}
		if (!in_array($key, self::$testAllowedHosts ?? array(), true)) return false;
		return array('url' => $url, 'host' => $host, 'port' => $port, 'ip' => '127.0.0.1', 'ips' => array('127.0.0.1'));
	}

	/**
	 * $url as a valid http(s) URL in ASCII, or false. As in a browser, an international host name is converted to
	 * punycode, and other characters that a URL cannot contain are percent-encoded. A URL without any is returned as
	 * given (not in the browser's canonical form), because clients sign the URL they send with their API key.
	 *
	 * This is about syntax only: resolve() decides whether the URL may be fetched.
	 */
	public static function normalise(string $url): string|false
	{
		if (preg_match('/[^\x21-\x7E]/', $url) === 1) {
			// not UTF-8, e.g. /caf%E9 of a Latin-1 site after PHP decoded the query string: keep the bytes
			if (!mb_check_encoding($url, 'UTF-8')) {
				$url = (string)preg_replace_callback('/[\x80-\xFF]/', static fn(array $m) => rawurlencode($m[0]), $url);
			}
			$url = (string)\Uri\WhatWg\Url::parse($url)?->toAsciiString();
		}
		return (preg_match('!^https?://!i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false) ? $url : false;
	}

	/**
	 * Parse and validate a URL, resolve its host, and return the vetted target.
	 * Optional $hostCache caches host -> public IPs|false for the caller's request lifetime
	 * (all URL syntax, scheme, credential, and port checks still run on every call).
	 *
	 * @param ?array<string, non-empty-list<string>|false> $hostCache
	 * @return Target|false
	 */
	public static function resolve(string $url, ?array &$hostCache = null): array|false
	{
		if ($url === '' || strlen($url) > 2048) return false;
		if (self::$testAllowedHosts !== null || self::$testHostIpMap !== null) {
			return self::resolveForTest($url);
		}
		if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) return false;

		$parts = parse_url($url);
		if ($parts === false || !isset($parts['scheme'], $parts['host'])) return false;

		$scheme = strtolower($parts['scheme']);
		if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) return false;
		if (isset($parts['user']) || isset($parts['pass'])) return false;

		$host = strtolower(rtrim($parts['host'], '.'));
		if ($host !== '' && $host[0] === '[' && substr($host, -1) === ']') {
			$host = substr($host, 1, -1);
		}
		if ($host === '' || strlen($host) > 253) return false;
		if (strpos($host, ':') !== false) {
			if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) return false;
		} elseif (!self::isAllowedHostname($host)) {
			return false;
		}

		$port = $parts['port'] ?? self::DEFAULT_PORTS[$scheme];
		if (!in_array($port, self::ALLOWED_PORTS, true)) return false;

		if ($hostCache !== null && array_key_exists($host, $hostCache)) {
			$ips = $hostCache[$host];
		} else {
			$ips = self::resolvePublicIps($host);
			if ($hostCache !== null) {
				$hostCache[$host] = $ips;
			}
		}
		if ($ips === false) return false;

		return array('url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'ips' => $ips);
	}

	/**
	 * Build a CURLOPT_RESOLVE entry pinning all validated addresses for dual-stack fallback.
	 *
	 * @param Target $target
	 */
	public static function formatResolveEntry(array $target): string
	{
		$inBrackets = static fn(string $host) => str_contains($host, ':') ? "[$host]" : $host;
		return $inBrackets($target['host']) . ":{$target['port']}:" . implode(',', array_map($inBrackets, $target['ips']));
	}

	/**
	 * Reject literal IPs written in odd notations and hosts that are obviously internal.
	 * Actual IP checks happen after DNS resolution in resolvePublicIps().
	 */
	private static function isAllowedHostname(string $host): bool
	{
		if ($host === 'localhost' || substr($host, -10) === '.localhost') return false;
		if (substr($host, -6) === '.local' || substr($host, -9) === '.internal') return false;
		if (substr($host, -5) === '.arpa') return false;
		if (preg_match('/^[a-z0-9.\-]+$/D', $host) !== 1) return false;
		if (preg_match('/^[0-9.]+$/', $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) === false) return false;
		return true;
	}

	/**
	 * Resolve host to all public IPs (preserving DNS order, deduplicated).
	 * Returns false if resolution fails or ANY resolved address is non-public.
	 *
	 * @return non-empty-list<string>|false
	 */
	public static function resolvePublicIps(string $host): array|false
	{
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return self::isPublicIp($host) ? array($host) : false;
		}
		$unique = array();
		foreach (self::lookUp($host) as $ip) {
			if (!is_string($ip) || !self::isPublicIp($ip)) return false;
			if (!in_array($ip, $unique, true)) {
				$unique[] = $ip;
			}
		}
		return $unique === array() ? false : $unique;
	}

	/** @return array<mixed> */
	private static function lookUp(string $host): array
	{
		if (self::$dnsResolver !== null) return (array)(self::$dnsResolver)($host);
		$ips = array();
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		foreach (is_array($records) ? $records : array() as $record) {
			if (isset($record['ip'])) $ips[] = $record['ip'];
			if (isset($record['ipv6'])) $ips[] = $record['ipv6'];
		}
		return $ips === array() ? (array)@gethostbynamel($host) : $ips;
	}

	/**
	 * True only for globally routable unicast addresses.
	 * Blocks loopback, private, link-local, CGNAT, multicast, reserved, and
	 * IPv4-mapped/compatible IPv6 forms of those, plus special-use IPv6 ranges.
	 */
	public static function isPublicIp(string $ip): bool
	{
		if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return false;

		if (strpos($ip, ':') !== false) {
			$bin = inet_pton($ip);
			if ($bin === false) return false;
			// IPv4-mapped ::ffff:a.b.c.d and IPv4-compatible ::a.b.c.d
			$prefix = substr($bin, 0, 12);
			if ($prefix === str_repeat("\x00", 10) . "\xff\xff" || $prefix === str_repeat("\x00", 12)) {
				return self::isPublicIp((string)inet_ntop(substr($bin, 12)));
			}
			// Reject fc00::/7 (ULA), fe80::/10 (link-local), 2002::/16 (6to4),
			// and special-use ranges inside 2000::/3 (IANA RFC 6890):
			// - 2001::/23 (IETF protocol assignments, incl. Teredo 2001::/32,
			//   Benchmarking 2001:2::/48, ORCHID 2001:10::/28, ORCHIDv2 2001:20::/28)
			// - 2001:db8::/32 (Documentation, RFC 3849)
			$first = ord($bin[0]);
			if (($first & 0xfe) === 0xfc) return false;
			if ($first === 0xfe && (ord($bin[1]) & 0xc0) === 0x80) return false;
			if ($first === 0x20 && ord($bin[1]) === 0x02) return false;
			if ($first === 0x20 && ord($bin[1]) === 0x01) {
				// 2001:0000::/23 covers 2001:0000:: through 2001:01ff::
				if ((ord($bin[2]) & 0xfe) === 0x00) return false;
				// 2001:0db8::/32 documentation prefix
				if ($bin[2] === "\x0d" && $bin[3] === "\xb8") return false;
			}
			// 64:ff9b::/96 well-known NAT64 (only allow if embedded IPv4 is public;
			// note 64:ff9b:1::/48 local-use NAT64 is rejected below by 2000::/3 check).
			if (substr($bin, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
				return self::isPublicIp((string)inet_ntop(substr($bin, 12)));
			}
			// Only global unicast 2000::/3 is allowed (blocks 100::/64 discard, 64:ff9b:1::/48, etc.).
			return ($first & 0xe0) === 0x20;
		}

		$long = ip2long($ip);
		if ($long === false) return false;
		$deny = array(
			array('0.0.0.0', 8), array('10.0.0.0', 8), array('100.64.0.0', 10),
			array('127.0.0.0', 8), array('169.254.0.0', 16), array('172.16.0.0', 12),
			array('192.0.0.0', 24), array('192.0.2.0', 24), array('192.88.99.0', 24),
			array('192.168.0.0', 16), array('198.18.0.0', 15), array('198.51.100.0', 24),
			array('203.0.113.0', 24), array('224.0.0.0', 4), array('240.0.0.0', 4),
		);
		foreach ($deny as $cidr) {
			$net = ip2long($cidr[0]);
			$mask = -1 << (32 - $cidr[1]);
			if (($long & $mask) === ($net & $mask)) return false;
		}
		return true;
	}
}
