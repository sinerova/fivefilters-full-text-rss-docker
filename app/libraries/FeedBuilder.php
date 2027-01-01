<?php
declare(strict_types=1);

/** Makes the full-text feed of a channel: fetches each item's page, extracts the article and writes the new item. */
final class FeedBuilder
{
    /** Pages that were, and were not, fetched. */
    private int $fetched = 0;
    private int $failed = 0;
    private int $written = 0;

    public function __construct(
        private readonly Options $options,
        private readonly Request $request,
        private readonly HttpClient $http,
        private readonly Pages $pages,
        private readonly ContentExtractor $extractor,
        private readonly UrlPolicy $policy,
    ) {
    }

    /** True if nothing was fetched: the site may be down for a moment. */
    public function hasFailed(): bool
    {
        return $this->fetched === 0 && ($this->failed > 0 || $this->written === 0);
    }

    public function build(Channel $channel, string $selfLink): FeedWriter
    {
        $feed = new FeedWriter();
        $feed->setTitle($channel->title);
        $feed->setDescription($channel->description);
        $feed->setXsl('css/feed.xsl'); // for browsers
        if ($channel->ttl !== null) {
            $feed->setTtl($channel->ttl);
        }
        $feed->setSelf($selfLink);
        $feed->setAlternate($this->request->url, 'Source URL');
        $feed->setRelated('http://www.subtome.com/#/subscribe?feeds=' . urlencode($selfLink) . '&back=' . urlencode($selfLink), 'Subscribe to feed');
        $feed->setLink($channel->link);
        $feed->setImage($channel->title, $channel->link, (string)$channel->image);

        $allowed = array_filter($channel->entries, fn(Entry $entry) => $entry->url === '' || $this->policy->allows($entry->url));
        if ($this->request->html === null) {
            Debug::log('Fetching feed items');
            $this->http->fetchAll(array_values(array_filter(array_map(static fn(Entry $entry) => $entry->url, $allowed), static fn(string $url) => $url !== '')));
        }
        foreach ($channel->entries as $i => $entry) {
            Debug::log('Processing feed item ' . ($i + 1) . ": $entry->permalink");
            $item = $this->item($channel, $entry, isset($allowed[$i]), $feed);
            if ($item !== null) {
                $feed->addItem($item);
                $this->written++;
            }
        }
        return $feed;
    }

    /** The item for the new feed, or null to leave it out. */
    private function item(Channel $channel, Entry $entry, bool $isAllowed, FeedWriter $feed): ?FeedItem
    {
        $page = $isAllowed ? $this->page($entry) : NoPage::Failed;
        $article = $page instanceof HtmlPage ? $this->extract($page) : null;
        $isUnwanted = $page === NoPage::Excluded || $this->isUnwantedAd($article, $channel);
        $content = $isUnwanted ? null : $this->content($entry, $page, $article);
        if ($content === null) {
            return null;
        }
        $title = Channel::plain($page instanceof MediaFile ? $page->name : ($article?->body === null ? '' : $article->title));
        if ($channel->isPage && $page !== NoPage::Failed) {
            $feed->setTitle($title);
        }
        return new ItemWriter($this->options, $this->request, $channel)->write($entry, $page, $article, $content, $title);
    }

    private function page(Entry $entry): HtmlPage|MediaFile|NoPage
    {
        $page = $this->pages->of($entry);
        if ($page !== NoPage::Failed) {
            $this->fetched++;
        } elseif ($entry->url !== '') {
            $this->failed++;
        }
        return $page;
    }

    private function isUnwantedAd(?Article $article, Channel $channel): bool
    {
        return $this->options->remove_native_ads && $article?->body !== null && $article->isNativeAd && !$channel->isPage;
    }

    /** Null to leave the item out, as its content could not be extracted. */
    private function content(Entry $entry, HtmlPage|MediaFile|NoPage $page, ?Article $article): ArticleContent|string|null
    {
        return match (true) {
            $page instanceof MediaFile => $page->html(),
            $page instanceof HtmlPage && $article?->body !== null => $this->articleContent($article, $article->body, $page),
            $this->request->isArticle => '',
            $this->request->excludeFailed => null,
            default => $this->options->error_message . $entry->item?->get_description(),
        };
    }

    private function extract(HtmlPage $page): Article
    {
        Debug::log('Attempting to extract content');
        $article = $this->extractor->extract($page->html, $page->url);
        if ($this->request->debug === DebugOutput::ParsedHtml) {
            throw new Refused(HtmlSanitizer::toHtml($article->readability->dom, false, true));
        }
        return $article;
    }

    private function articleContent(Article $article, Dom\Element $body, HtmlPage $page): ArticleContent
    {
        $nextPages = [];
        $mayContinue = !$page->isWhole && $this->options->multipage && $this->options->max_multipage > 0 && !$this->request->content instanceof NoContent;
        if ($article->nextPage !== null && $mayContinue) {
            $nextPages = $this->pages->after($article, $page->url);
            if ($nextPages === []) {
                $note = $article->readability->createElement('p');
                $note->appendChild($article->readability->createElement('em'))->textContent = 'This article appears to continue on subsequent pages which we could not extract';
                $body->appendChild($note);
            }
        }
        return ArticleContent::of($article, $body, $nextPages, $page->url, $this->request->links, $this->options->rewrite_relative_urls);
    }
}
