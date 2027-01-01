<?php
declare(strict_types=1);

/** The address of a feed, which readers subscribe to. It names an access key by its number and a hash. */
final readonly class SelfLink
{
    /** Parameters passed on as they were given. */
    private const array PASSED_ON = [
        'html', 'accept', 'links', 'images', 'exc', 'format', 'l', 'lang', 'xss', 'use_extracted_title', 'use_effective_url',
        'content', 'summary', 'debug', 'proxy',
    ];

    /**
     * @param array<mixed> $query the request's parameters
     * @param array<mixed> $server $_SERVER
     */
    public function __construct(private Options $options, private Request $request, private array $query, private array $server)
    {
    }

    public function absolute(): string
    {
        $folder = rtrim(str_replace('\\', '/', dirname($this->server('SCRIPT_NAME'))), '/');
        if (preg_match('!^/[a-zA-Z0-9_./\-]*$!', $folder) !== 1) {
            $folder = '';
        }
        $base = rtrim(Urls::http($this->options->public_url), '/');
        return ($base === '' ? $this->host() : $base) . "$folder/" . $this->relative();
    }

    /** Relative to the application's folder. */
    public function relative(): string
    {
        $url = $this->request->url;
        // http:// is added again when the request comes in. Not to HTTP://, which would change the URL that is hashed.
        $link = 'makefulltextfeed.php?url=' . urlencode(str_starts_with($url, 'http://') ? substr($url, 7) : $url);
        $key = $this->request->key;
        if ($key !== null) {
            $link .= '&key=' . urlencode((string)$key) . '&hash=' . Request::hash($this->options->api_keys[$key], $url);
        }
        if (is_string($this->query['max'] ?? null)) {
            $link .= '&max=' . (int)$this->query['max'];
        }
        foreach (self::PASSED_ON as $name) {
            $value = $this->query[$name] ?? null;
            if (is_string($value)) {
                $link .= "&$name" . ($value === '' ? '' : '=' . urlencode($value)); // &xss stays &xss
            }
        }
        return $link;
    }

    private function host(): string
    {
        $trusted = $this->options->trust_forwarded_headers;
        $isForwardedHttps = $trusted && strtolower($this->first('HTTP_X_FORWARDED_PROTO')) === 'https';
        $isHttps = $isForwardedHttps || !in_array(strtolower($this->server('HTTPS')), ['', 'off'], true);
        $forwarded = $trusted ? [$this->first('HTTP_X_FORWARDED_HOST'), trim($this->server('HTTP_HOST'))] : [];
        $host = array_find($forwarded, static fn(string $host) => preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.\-]+)(?::\d{1,5})?$/', $host) === 1);
        return ($isHttps ? 'https://' : 'http://') . ($host ?? $this->ownHost($isHttps ? 443 : 80));
    }

    private function ownHost(int $defaultPort): string
    {
        $name = trim($this->server('SERVER_NAME'));
        $name = preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.\-]+)$/', $name) === 1 ? $name : 'localhost';
        $port = (int)$this->server('SERVER_PORT');
        return $name . ($port > 0 && $port <= 65535 && $port !== $defaultPort ? ":$port" : '');
    }

    /** The first of a header's values, which the proxy nearest to the client set. */
    private function first(string $name): string
    {
        return trim(explode(',', $this->server($name))[0]);
    }

    private function server(string $name): string
    {
        $value = $this->server[$name] ?? '';
        return is_scalar($value) ? (string)$value : '';
    }
}
