<?php
/**
 * Host name matching for the allowed_hosts option.
 *
 * A host matches an entry when it is equal to it or is a subdomain of it
 * (comparison at label boundaries, never a substring match). Case, a trailing dot
 * and IDN spelling are ignored.
 */
final class HostList {
	public static function normalise($host) {
		$host = strtolower(rtrim(trim((string)$host), '.'));
		if (preg_match('/[^\x00-\x7f]/', $host)) {
			$host = Uri\WhatWg\Url::parse('http://'.$host.'/')?->getAsciiHost() ?? $host;
		}
		return $host;
	}

	/** @param string[] $list */
	public static function matches($host, array $list) {
		$host = self::normalise($host);
		if ($host === '') return false;
		foreach ($list as $entry) {
			$entry = ltrim(self::normalise($entry), '.');
			if ($entry === '') continue;
			if ($host === $entry) return true;
			if (strlen($host) > strlen($entry) && substr($host, -strlen($entry) - 1) === '.'.$entry) return true;
		}
		return false;
	}

	/** True if the URL's host is covered by $list. URLs without a host never match. */
	public static function urlMatches($url, array $list) {
		$host = parse_url((string)$url, PHP_URL_HOST);
		return is_string($host) && self::matches($host, $list);
	}
}
