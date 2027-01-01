<?php
declare(strict_types=1);

/** A page to extract an article from. */
final readonly class HtmlPage
{
    /** @param bool $isWhole it has the whole article, so there are no next pages to look for */
    public function __construct(public string $url, public ?string $mime, public string $html, public bool $isWhole)
    {
    }
}

/** A file that an item links to, such as an image or a PDF. */
final readonly class MediaFile
{
    public function __construct(public string $url, public string $mime, public string $name)
    {
    }

    public function html(): string
    {
        $url = htmlspecialchars(Urls::http($this->url), ENT_QUOTES, 'UTF-8');
        $name = htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8');
        $isImage = str_starts_with($this->mime, 'image/');
        return "<a href=\"$url\">" . ($isImage ? "<img src=\"$url\" alt=\"$name\" />" : "Download $name") . '</a>';
    }
}

enum NoPage
{
    /** It could not be fetched. */
    case Failed;
    /** The options say to leave it out. */
    case Excluded;
}

/** Fetches the pages of articles. */
final readonly class Pages
{
    public function __construct(
        private Options $options,
        private Request $request,
        private HttpClient $http,
        private ContentExtractor $extractor,
        private SiteConfigs $configs,
        private UrlPolicy $policy,
    ) {
    }

    /** What is at $entry's address, or the whole article if the page links to it (single_page_link). */
    public function of(Entry $entry): HtmlPage|MediaFile|NoPage
    {
        if ($this->request->html !== null) {
            return new HtmlPage($entry->url, 'text/html', $this->clean($this->request->html), true);
        }
        $response = $entry->url === '' ? null : $this->http->get($entry->url);
        if ($response === null || !$response->isOk()) {
            return NoPage::Failed;
        }
        $page = $this->read($response, false);
        if (!$page instanceof HtmlPage) {
            return $page;
        }
        if ($this->request->debug === DebugOutput::RawHtml) {
            throw new Refused("$response->headers\n$page->html");
        }
        $whole = $this->options->singlepage ? $this->wholeArticle($entry, $page) : null;
        return $whole === null ? $page : $this->read($whole, true);
    }

    private function read(Response $response, bool $isWhole): HtmlPage|MediaFile|NoPage
    {
        $mime = $response->mime();
        $rule = $this->mimeRule($mime);
        return match (true) {
            !$this->policy->allows($response->url), ($rule['action'] ?? '') === 'exclude' => NoPage::Excluded,
            $rule !== null && $mime !== null => new MediaFile($response->url, $mime, $rule['name']),
            default => new HtmlPage($response->url, $mime, $this->clean(Charset::toUtf8($response->body, $response->headers)), $isWhole),
        };
    }

    /** @return ?array{action: string, name: string} */
    private function mimeRule(?string $mime): ?array
    {
        $rules = $this->options->content_type_exc;
        return $rules[(string)$mime] ?? $rules[explode('/', (string)$mime)[0]] ?? null;
    }

    private function clean(string $html): string
    {
        return str_replace('</[>', '', $html);
    }

    private function wholeArticle(Entry $entry, HtmlPage $page): ?Response
    {
        $rules = $this->configs->forPage($page->url, $page->html);
        $links = $rules->all('single_page_link');
        $inFeed = $links === [] ? $rules->all('single_page_link_in_feed') : [];
        if ($links === [] && $inFeed === []) {
            return null;
        }
        $parsed = $this->extractor->parse($inFeed === [] ? $page->html : (string)$entry->item?->get_description(), $page->url)->dom;
        $xpaths = new XPaths($parsed);
        $applies = static fn(string $link) => !isset($rules->conditions[$link]) || $xpaths->matches($rules->conditions[$link]);
        $link = $xpaths->link(array_filter([...$links, ...$inFeed], $applies));
        $url = $link === null ? null : Urls::resolve(Urls::baseOf($parsed, $page->url), $link);
        return $url === null || $url === $page->url ? null : $this->fetch($url, $url);
    }

    /**
     * The pages after the first one of an article, or none if one of them cannot be read.
     *
     * @return list<Article>
     */
    public function after(Article $first, string $url): array
    {
        $seen = [$url];
        $pages = [];
        $last = $first;
        while ($last->nextPage !== null && count($pages) < $this->options->max_multipage) {
            $next = Urls::resolve($last->base, $last->nextPage);
            if (in_array($next, $seen, true)) {
                break; // the last page links to an earlier one
            }
            $response = $next === null || $this->http->isLate() ? null : $this->fetch($next);
            if ($response === null || $this->mimeRule($response->mime()) !== null) {
                return [];
            }
            if (in_array($response->url, $seen, true)) {
                break;
            }
            array_push($seen, $next, $response->url);
            $last = $this->extractor->extract($this->clean(Charset::toUtf8($response->body, $response->headers)), $response->url);
            if ($last->body === null) {
                return [];
            }
            $pages[] = $last;
        }
        return $pages;
    }

    /** A page that another one links to. */
    private function fetch(string $url, ?string $referer = null): ?Response
    {
        $response = match (true) {
            !$this->policy->allows($url) => null,
            $referer === null => $this->http->get($url),
            default => $this->http->get($url, referer: $referer),
        };
        return $response !== null && $response->isOk() && $this->policy->allows($response->url) ? $response : null;
    }
}
