<?php
declare(strict_types=1);

/** Answers a request: with the cached result, or a new one. */
final readonly class Service
{
    /** How long to keep a result (at most cache_time) if no page could be fetched. */
    private const int SECONDS_ON_FAILURE = 300;

    /** @param array<mixed> $query the request's parameters */
    private function __construct(private Options $options, private Request $request, private array $query)
    {
    }

    /**
     * @param array<mixed> $query the request's parameters
     * @param bool $isArticle extract.php, which answers with one article as JSON
     */
    public static function answer(Options $options, array $query, bool $isArticle): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; style-src 'self'; img-src http: https:");
        if ($options->cors) {
            header('Access-Control-Allow-Origin: *');
        }
        try {
            if (!$options->enabled) {
                throw new Refused('The full-text RSS service is currently disabled');
            }
            Debug::$on = isset($query['debug']) && ($options->debug === true || $options->debug === 'user');
            if (Debug::$on) {
                header('Content-Type: text/plain; charset=utf-8');
            }
            new self($options, Request::from($options, $query, $isArticle), $query)->run();
        } catch (Refused $refused) {
            if (!headers_sent()) { // as they are after debug output
                http_response_code($refused->getCode());
                header('Cache-Control: no-store'); // for one, DNS may answer again in a moment
            }
            echo $refused->getMessage();
        }
    }

    private function run(): void
    {
        $self = new SelfLink($this->options, $this->request, $this->query, $_SERVER);
        if ($this->request->showsKey) {
            // Relative, so that it is right whatever host, port and path the client reaches us by.
            Debug::log('Location: ' . $self->relative());
            if (!Debug::$on) {
                header('Location: ' . $self->relative());
            }
            return;
        }
        $proxy = $this->proxy();
        $cache = $this->cache();
        // Everything that can change the result. The links to the feed itself have the request's parameters as they are.
        $id = hash('sha256', serialize([5, $this->request, $this->options, $self->absolute()]));
        $expires = null;
        $cached = $cache?->load($id, $expires);
        if (is_string($cached)) {
            $this->send($cached, (int)$expires - time());
            return;
        }

        [$result, $seconds] = $this->make($self, $proxy);
        Debug::log('Done!');
        if (Debug::$on) {
            return;
        }
        $this->send($result, $seconds);
        if ($cache !== null) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request(); // the client need not wait for the cache
            }
            $cache->save($result, $id, $seconds);
        }
    }

    /**
     * @param ?array{host?: string, auth?: string} $proxy
     * @return array{string, int} the result, and how long to keep it
     */
    private function make(SelfLink $self, ?array $proxy): array
    {
        $options = $this->options;
        $configs = new SiteConfigs(dirname(__DIR__) . '/site_config/custom', dirname(__DIR__) . '/site_config/standard', $options->fingerprints);
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $deadline = (is_float($start) ? $start : microtime(true)) + ($options->max_wall_time > 0 ? $options->max_wall_time : INF);
        $http = new HttpClient($options, $configs, $proxy, $deadline);
        // After the cache, as it looks the host up. The message does not say why: that would tell what hosts resolve to.
        if ($this->request->html === null && !$http->mayFetch($this->request->url)) {
            throw new Refused('This URL cannot be fetched', 400);
        }
        $extractor = new ContentExtractor($configs, $this->request->images);
        $pages = new Pages($options, $this->request, $http, $extractor, $configs);
        $builder = new FeedBuilder($options, $this->request, $http, $pages, $extractor);
        $channel = $this->channel($http);
        $feed = $builder->build($channel, $self->absolute());
        $result = match (true) {
            $this->request->isArticle => $feed->articleDocument($this->request->summary, $this->request->content instanceof TextContent),
            $this->request->json => $feed->jsonDocument(),
            default => $feed->rssDocument(),
        };
        // If the site is down, do not ask it again every time, but soon.
        return [$result, min($options->cache_time * 60, $builder->hasFailed($channel) ? self::SECONDS_ON_FAILURE : PHP_INT_MAX)];
    }

    /** What is at the request's address: a feed, or else a page. */
    private function channel(HttpClient $http): Channel
    {
        $url = $this->request->url;
        if ($this->request->accept === Accept::Html) {
            return Channel::ofPage($url);
        }
        Debug::log('Attempting to process URL as feed');
        $http->userAgent = HttpClient::FEED_READER;
        $response = $http->get($url, keep: true);
        // Some sites refuse user agents that are not a browser. The client keeps the second response, which is the page
        // to extract if it is not a feed.
        $http->userAgent = HttpClient::BROWSER;
        if ($response !== null && $response->status >= 400) {
            $http->forget($url);
            $response = $http->get($url, keep: true);
        }
        $feed = $response !== null && $response->isOk() ? Channel::ofFeed($response, $this->request->max) : null;
        if ($feed === null && $this->request->accept === Accept::Feed) {
            throw new Refused("Sorry, couldn't parse as feed");
        }
        return $feed ?? Channel::ofPage($url);
    }

    private function cache(): ?FileCache
    {
        $options = $this->options;
        if (!$options->caching || $this->request->html !== null || Debug::$on) {
            return null;
        }
        $folder = $options->cache_dir . ($this->request->key === null ? '/rss' : '/rss-with-key');
        return new FileCache($folder, $options->cache_time * 60, $options->cache_directory_level, $options->cache_cleanup);
    }

    private function send(string $result, int $seconds): void
    {
        header('Content-Type: ' . ($this->request->json ? 'application/json' : 'text/xml') . '; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        if ($this->options->cache_time > 0) {
            header("Cache-Control: public, max-age=$seconds");
            header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT');
        }
        echo $result;
    }

    /** @return ?array{host?: string, auth?: string} the proxy to use, or null for a direct connection */
    private function proxy(): ?array
    {
        $servers = $this->options->proxy_servers;
        $asked = $this->query['proxy'] ?? null;
        if ($asked !== null && $servers !== [] && !$this->options->allow_proxy_override) {
            throw new Refused('Proxy overriding is disabled.');
        }
        $name = self::proxyName($servers, $this->chosenProxy($asked));
        $server = $name === null ? 'direct' : $servers[$name];
        Debug::log($server === 'direct' ? 'Proxy will not be used' : "Proxy $name will be used.");
        return $server === 'direct' ? null : $server;
    }

    /** The name of a proxy, true for a random one or false for none. In a request these are 1 and 0. */
    private function chosenProxy(mixed $asked): mixed
    {
        return match ($asked) {
            null => $this->options->proxy,
            '0' => false,
            '1' => true,
            default => $asked,
        };
    }

    /** @param array<int|string, mixed> $servers */
    private static function proxyName(array $servers, mixed $asked): ?string
    {
        return match (true) {
            $servers === [], $asked === false => null,
            $asked === true => (string)array_rand($servers),
            is_string($asked) && isset($servers[$asked]) => $asked,
            default => throw new Refused('Proxy not recognised.'),
        };
    }
}
