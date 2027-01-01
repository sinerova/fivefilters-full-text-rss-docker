<?php
declare(strict_types=1);

use Uri\WhatWg\Url;

/**
 * Fetches pages and feeds, in parallel with curl_multi, and follows their redirects.
 *
 * Every request, and each redirect, goes through SafeHttpUrl: the address must be public, the connection is pinned to
 * the addresses that were checked, and a check before the request is sent makes sure that it is to one of them.
 *
 * @author Keyvan Minoukadeh (Humble HTTP Agent)
 * @copyright 2011-2016 Keyvan Minoukadeh
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPL v3
 */
final class HttpClient
{
    /** Desktop Chrome. It freezes the minor parts of this string, so it stays current. Site rules can set another one. */
    public const string BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    /** For feeds: some hosts give browsers a page instead. */
    public const string FEED_READER = 'PHP/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    private const string REFERER = 'http://www.google.co.uk/url?sa=t&source=web&cd=1';
    /** How much of a page is searched for a <meta> refresh. */
    private const int REFRESH_BYTES = 131072;

    public string $userAgent = self::BROWSER;
    /** @var array<string, ?Response> by the address asked for; null if it could not be fetched */
    private array $responses = [];
    /** @var array<string, array<non-empty-string>> libcurl's cookies of each redirect chain, by the address asked for */
    private array $cookies = [];
    /** @var ?array<string, non-empty-list<string>|false> by host */
    private ?array $addresses = [];
    private readonly CurlShareHandle $share;
    private readonly UrlPolicy $policy;
    private readonly int $maxParallel;

    /**
     * @param ?array{host?: string, auth?: string} $proxy
     * @param float $deadline when every transfer ends (a UNIX timestamp)
     */
    public function __construct(
        private readonly Options $options,
        private readonly SiteConfigs $configs,
        private readonly ?array $proxy = null,
        private readonly float $deadline = INF,
    ) {
        $this->policy = new UrlPolicy($options);
        $this->maxParallel = max(1, min(20, $options->max_parallel_requests));
        // Connections and TLS sessions are shared, so that requests to a host reuse its connection. The DNS cache is not:
        // each transfer is pinned to its own checked addresses, and a reused connection is checked against them too.
        $this->share = curl_share_init();
        curl_share_setopt($this->share, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
        curl_share_setopt($this->share, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
    }

    /** False if the operator or the guard does not let us fetch $url, which can be where a redirect goes. */
    public function mayFetch(string $url): bool
    {
        $allowed = $this->policy->allows($url) && SafeHttpUrl::resolve((string)SafeHttpUrl::normalise($url), $this->addresses) !== false;
        if (!$allowed) {
            Debug::log("Blocked URL (by the options, or its scheme, port or non-public address): $url");
        }
        return $allowed;
    }

    public function isLate(): bool
    {
        return microtime(true) >= $this->deadline;
    }

    /**
     * The response to $url, or null if it cannot be fetched. It is forgotten, to free memory, unless $keep.
     */
    public function get(string $url, bool $keep = false, string $referer = self::REFERER): ?Response
    {
        if (!array_key_exists($url, $this->responses)) {
            $this->fetchAll([$url], $referer);
        }
        $response = $this->responses[$url] ?? null;
        if (!$keep && $response !== null) {
            unset($this->responses[$url]);
        }
        return $response;
    }

    public function forget(string $url): void
    {
        unset($this->responses[$url]);
    }

    /**
     * Fetches $urls, for get().
     *
     * @param list<string> $urls
     */
    public function fetchAll(array $urls, string $referer = self::REFERER): void
    {
        $queue = [];
        foreach ($urls as $url) {
            // Looking up hosts can be slow, so stop when there is no time left.
            if (!array_key_exists($url, $this->responses) && !$this->isLate() && $this->mayFetch($url)) {
                $queue[$url] = $url;
            }
        }
        for ($hop = 0; $queue !== [] && $hop <= max(0, min(10, $this->options->max_redirects)) && !$this->isLate(); $hop++) {
            Debug::log('Fetching ' . count($queue) . ' addresses' . ($hop > 0 ? " (redirect $hop)" : ''));
            $queue = $this->fetchOnce($queue, $referer);
        }
        $this->cookies = [];
    }

    /**
     * @param array<string, string> $queue the address to request, by the one asked for
     * @return array<string, string> the same for the redirects
     */
    private function fetchOnce(array $queue, string $referer): array
    {
        $requests = [];
        foreach ($queue as $asked => $url) {
            $url = explode('#', (string)SafeHttpUrl::normalise($this->rewrite($url)), 2)[0];
            $this->responses[$asked] = null;
            // rewrite() can lead to another host, so the options count here, too.
            $target = $this->policy->allows($url) ? SafeHttpUrl::resolve($url, $this->addresses) : false;
            if ($target !== false) {
                $requests[$asked] = $this->request($url, $target, $referer);
            }
        }
        $this->transfer($requests);
        return array_filter(array_map($this->redirect(...), array_intersect_key($this->responses, $requests)), is_string(...));
    }

    /**
     * @param array{url: string, host: string, port: int, ip: string, ips: non-empty-list<string>} $target
     * @return array{Transfer, array<int, mixed>, bool} the cURL options, and whether they have a Cookie header
     */
    private function request(string $url, array $target, string $referer): array
    {
        $options = $this->options;
        $own = $this->configs->forPage($url)->headers;
        $maxBytes = max(1024, $options->max_response_bytes);
        $transfer = new Transfer(array_keys($options->content_type_exc), $maxBytes);
        $timeout = (int)max(1, min($options->http_timeout, ceil($this->deadline - microtime(true))));
        $curl = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => self::headers([
                'Cookie' => $own['cookie'] ?? '', // else libcurl sends those that the site set
                'User-Agent' => $own['user-agent'] ?? $this->userAgent,
                'Referer' => $own['referer'] ?? $referer, // for picky sites
                'Accept-Encoding' => $own['accept-encoding'] ?? 'gzip',
            ]),
            CURLOPT_ENCODING => 'gzip', // decode it
            CURLOPT_HEADERFUNCTION => $transfer->header(...),
            CURLOPT_WRITEFUNCTION => $transfer->write(...),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_LOW_SPEED_LIMIT => max(0, $options->http_low_speed_limit),
            CURLOPT_LOW_SPEED_TIME => max(0, $options->http_low_speed_time),
            CURLOPT_NOPROGRESS => false,
            // $transfer counts the bytes of the decompressed body, this those that come over the network.
            CURLOPT_PROGRESSFUNCTION => fn(CurlHandle $handle, int $size, int $received): int => (int)($received > $maxBytes || $this->isLate()),
            CURLOPT_FOLLOWLOCATION => false, // each redirect is checked first
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SHARE => $this->share,
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true, // those of a proxy
            CURLOPT_COOKIEFILE => '', // no file: turns on libcurl's cookies
            CURLOPT_RESOLVE => [SafeHttpUrl::formatResolveEntry($target)],
        ];
        // Through a proxy, the connection is to the proxy, which looks up the host again: it must refuse private addresses.
        $curl += ($this->proxy['host'] ?? '') !== ''
            ? [CURLOPT_PROXY => $this->proxy['host'], CURLOPT_PROXYUSERPWD => $this->proxy['auth'] ?? null]
            : [CURLOPT_PREREQFUNCTION => self::pinnedAddressCheck($target['ips'])];
        return [$transfer, $curl, isset($own['cookie'])];
    }

    /**
     * Without CR, LF and NUL, so that no value can add a header of its own.
     *
     * @param array<string, string> $values
     * @return list<string>
     */
    private static function headers(array $values): array
    {
        $headers = [];
        foreach ($values as $name => $value) {
            $value = str_replace(["\r", "\n", "\0"], '', $value);
            if ($value !== '') {
                Debug::log("$name: $value");
                $headers[] = "$name: $value";
            }
        }
        return $headers;
    }

    /**
     * A CURLOPT_PREREQFUNCTION callback that lets a request be sent only on a connection to one of $ips (in any
     * notation). libcurl calls it once the connection is made, or taken from the connection cache, before it sends the
     * request; the transfer then fails with CURLE_ABORTED_BY_CALLBACK.
     *
     * @param list<string> $ips
     * @return Closure(CurlHandle, string): int
     */
    public static function pinnedAddressCheck(array $ips): Closure
    {
        $allowed = array_filter(array_map(inet_pton(...), $ips), is_string(...));
        return static fn(CurlHandle $handle, string $ip): int => in_array(inet_pton($ip), $allowed, true) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
    }

    /**
     * Runs the requests, at most $maxParallel at a time, and sets their responses.
     *
     * @param array<string, array{Transfer, array<int, mixed>, bool}> $requests by the address asked for
     */
    private function transfer(array $requests): void
    {
        $multi = curl_multi_init();
        $active = [];
        while ($requests !== [] || $active !== []) {
            while ($requests !== [] && count($active) < $this->maxParallel) {
                $asked = array_key_first($requests);
                [$transfer, $options, $ownCookies] = $requests[$asked];
                unset($requests[$asked]);
                $earlier = $this->cookies[$asked] ?? [];
                $sent = $ownCookies ? [] : $earlier;
                $handle = self::handle($options, $sent);
                // One that cannot be added has no response.
                if (curl_multi_add_handle($multi, $handle) === CURLM_OK) {
                    $active[spl_object_id($handle)] = [$asked, $transfer, array_diff($earlier, $sent)];
                }
            }
            if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                break;
            }
            $done = curl_multi_info_read($multi);
            if ($done === false) { // none has finished: wait for the network
                if (curl_multi_select($multi) === -1) {
                    usleep(1000);
                }
                continue;
            }
            /** @var CurlHandle $handle */
            $handle = $done['handle'];
            [$asked, $transfer, $unsent] = $active[spl_object_id($handle)];
            unset($active[spl_object_id($handle)]);
            $this->responses[$asked] = self::response($handle, $transfer, $done['result'] === CURLE_OK);
            // A later cookie replaces an earlier one. (The response cannot delete one that was not sent.)
            $this->cookies[$asked] = array_merge($unsent, array_filter(curl_getinfo($handle, CURLINFO_COOKIELIST), static fn(string $cookie) => $cookie !== ''));
            curl_multi_remove_handle($multi, $handle);
        }
    }

    /**
     * @param array<int, mixed> $options
     * @param array<non-empty-string> $cookies in libcurl's format (CURLINFO_COOKIELIST)
     */
    private static function handle(array $options, array $cookies): CurlHandle
    {
        $handle = curl_init();
        curl_setopt_array($handle, $options);
        foreach ($cookies as $cookie) {
            curl_setopt($handle, CURLOPT_COOKIELIST, $cookie);
        }
        return $handle;
    }

    private static function response(CurlHandle $handle, Transfer $transfer, bool $ok): ?Response
    {
        if (!$ok && !$transfer->headersOnly) {
            Debug::log('Request failed: ' . curl_error($handle));
            return null;
        }
        return new Response(curl_getinfo($handle, CURLINFO_EFFECTIVE_URL), curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $transfer->headers, $transfer->body);
    }

    /** Where $response redirects to, if we may follow it. */
    private function redirect(?Response $response): ?string
    {
        if ($response === null) {
            return null;
        }
        $location = preg_match('/^Location:(.*)$/mi', $response->headers, $match) === 1 ? trim($match[1]) : null;
        $isRedirect = in_array($response->status, [300, 301, 302, 303, 307], true) || ($response->status > 307 && $response->status < 400);
        $url = $isRedirect && $location !== null ? Url::parse($location, Url::parse($response->url))?->toAsciiString() : $this->refresh($response);
        return $url !== null && $this->mayFetch($url) ? $url : null;
    }

    /** The target of a <meta http-equiv="refresh">. */
    private function refresh(Response $response): ?string
    {
        $html = substr($response->body, 0, self::REFRESH_BYTES);
        if (stripos($html, 'refresh') === false) {
            return null;
        }
        // The site's replacements first: some pages have one in a comment for old browsers, which they remove.
        $target = self::parseMetaRefresh($this->configs->forPage($response->url)->replaceStrings($html));
        $base = Url::parse(Urls::resolve($response->url, '') ?? $response->url);
        return $target === null ? null : Url::parse(htmlspecialchars_decode($target), $base)?->toAsciiString();
    }

    /**
     * Handles any attribute order, quoting style and delay, "url=" in any case, and ignores HTML comments (e.g. IE
     * conditional comments). A refresh without a URL (reload the same page) is not a redirect.
     *
     * @return ?string the raw (entity-encoded) URL
     */
    public static function parseMetaRefresh(string $html): ?string
    {
        $html = substr($html, 0, self::REFRESH_BYTES);
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
        preg_match_all('/<meta\b[^>]*>/i', $html, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/\bhttp-equiv\s*=\s*(["\']?)\s*refresh\s*\1(?=[\s\/>]|$)/i', $tag) === 1
                && preg_match('/\bcontent\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $content) === 1
                && preg_match('/^\s*\d+(?:\.\d*)?\s*[;,]\s*(?:url\s*=\s*)?(["\']?)(.+?)\1\s*$/is', $content[1], $match) === 1
                && trim($match[2]) !== '') {
                return trim($match[2]);
            }
        }
        return null;
    }

    private function rewrite(string $url): string
    {
        foreach ($this->options->rewrite_url as $part => $replacements) {
            if (str_contains($url, $part)) {
                return strtr($url, $replacements);
            }
        }
        return $url;
    }
}
