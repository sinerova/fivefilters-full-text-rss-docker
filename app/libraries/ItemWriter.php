<?php
declare(strict_types=1);

/** Writes an item of the new feed, from the item of the original feed and the page it links to. */
final readonly class ItemWriter
{
    public function __construct(private Options $options, private Request $request, private Channel $channel)
    {
    }

    /** @param string $title the page's title, or '' */
    public function write(Entry $entry, HtmlPage|MediaFile|NoPage $page, ?Article $article, ArticleContent|string $content, string $title): FeedItem
    {
        $item = new FeedItem();
        $item->setTitle($this->title($entry, $page, $title));
        $link = $entry->url === '' ? Urls::http($entry->permalink) : $entry->url;
        $item->setLink($link);
        $this->addGuid($item, $entry, $link);
        $this->addContent($item, $entry, $page, $content);
        $date = (int)$entry->item?->get_date('U');
        $date = $date > 0 ? $date : $article?->date;
        if ($date !== null) {
            $item->setDate($date);
        }
        $add = static function (string $name, ?string ...$values) use ($item): void {
            foreach (array_filter($values, is_string(...)) as $value) {
                $item->addElement($name, $value);
            }
        };
        $add('dc:creator', ...$this->authors($entry, $article));
        foreach ($article->card ?? [] as $name => $value) {
            $add($name, $value);
        }
        $add('dc:language', $this->language($article, $content));
        $add('dc:format', $page instanceof NoPage ? null : $page->mime);
        $this->addIdentifier($item, $page, $link);
        $add('dc:type', $article?->isNativeAd === true ? 'Native Ad' : null);
        $add('category', ...array_map(static fn(\SimplePie\Category $category) => $category->get_label(), array_values($entry->item?->get_categories() ?? [])));
        $this->addEnclosures($item, $entry);
        return $item;
    }

    private function title(Entry $entry, HtmlPage|MediaFile|NoPage $page, string $title): ?string
    {
        $ofPage = $page !== NoPage::Failed && ($this->channel->isPage || ($title !== '' && !$this->request->feedTitles));
        $ofFeed = $entry->item?->get_title();
        return $ofPage ? $title : ($ofFeed === null ? null : Channel::plain($ofFeed));
    }

    private function addGuid(FeedItem $item, Entry $entry, string $link): void
    {
        $own = $entry->item?->get_item_tags('', 'guid')[0] ?? null;
        if ($own === null) {
            if ($link !== '') {
                $item->addElement('guid', $link, ['isPermaLink' => 'true']);
            }
            return;
        }
        $guid = Channel::text($own['data'] ?? null);
        if ($guid !== '' && preg_match('/^(javascript|data|vbscript):/i', $guid) !== 1) {
            $attributes = is_array($own['attribs'] ?? null) ? $own['attribs'][''] ?? null : null;
            $isPermaLink = is_array($attributes) && ($attributes['isPermaLink'] ?? '') === 'true' && Urls::http($guid) !== '';
            $item->addElement('guid', $guid, ['isPermaLink' => $isPermaLink ? 'true' : 'false']);
        }
    }

    private function addContent(FeedItem $item, Entry $entry, HtmlPage|MediaFile|NoPage $page, ArticleContent|string $content): void
    {
        $form = $this->request->content;
        $replace = static fn(string $message) => str_replace(
            ['{url}', '{effective-url}'],
            [htmlspecialchars($entry->permalink), $page instanceof NoPage ? '' : htmlspecialchars($page->url)],
            $message,
        );
        $parts = is_string($content) ? [$content] : [$replace($this->options->message_to_prepend), $content, $replace($this->options->message_to_append)];
        $parts = array_values(array_filter($parts, static fn(ArticleContent|string $part) => $part !== ''));
        $html = match (true) {
            $form instanceof TextContent => $this->text($parts, $form->width),
            default => implode('', array_map($this->html(...), $parts)),
        };
        if ($this->request->summary) {
            $item->setDescription($this->excerpt($content, $html));
        }
        if (!$form instanceof NoContent) {
            $item->setElement($this->request->summary ? 'content:encoded' : 'description', $form instanceof TextContent ? $this->forReaders($html) : $html);
        }
    }

    private function html(ArticleContent|string $part): string
    {
        if ($this->request->filter) {
            Debug::log('Filtering HTML to remove XSS');
        }
        return match (true) {
            is_string($part) => $this->request->filter ? HtmlSanitizer::clean($part) : $part,
            default => HtmlSanitizer::toHtml($part->element, $this->request->filter, $part->onlyInside),
        };
    }

    /** @param list<ArticleContent|string> $parts */
    private function text(array $parts, int $width): string
    {
        $texts = array_map(static fn(ArticleContent|string $part): string => is_string($part)
            ? HtmlToText::convert($part, $width)
            : HtmlToText::fromNode($part->element, $part->onlyInside, $width), $parts);
        return implode("\n\n", array_filter($texts, static fn(string $text) => $text !== ''));
    }

    private function forReaders(string $text): string
    {
        // An RSS description is HTML, and readers render it. Text that came from escaped markup on the page
        // (&lt;img onerror=...&gt;) is now literal markup, so escape it again. JSON is data and keeps the raw text.
        return $this->request->json ? $text : htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The first 55 words. */
    private function excerpt(ArticleContent|string $content, string $html): string
    {
        $text = match (true) {
            $content instanceof ArticleContent => HtmlSanitizer::breakTags($content->start()),
            $this->request->content instanceof TextContent => HtmlSanitizer::breakTags($html),
            default => HtmlSanitizer::stripTags($html),
        };
        $words = (array)preg_split("/[\n\r\t ]+/", $text, 56, PREG_SPLIT_NO_EMPTY);
        $text = implode(' ', array_slice($words, 0, 55)) . (count($words) > 55 ? '…' : '');
        return (string)preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', $text);
    }

    /** @return list<string> the feed's authors, or else the page's first one (rules often match those of other articles) */
    private function authors(Entry $entry, ?Article $article): array
    {
        $authors = $entry->item?->get_authors();
        if ($authors === null) {
            return array_slice($article->authors ?? [], 0, 1);
        }
        // SimplePie has the name of some authors as their email address.
        $names = array_map(static fn(\SimplePie\Author $author) => Channel::text($author->get_name() ?? $author->get_email()), $authors);
        return array_values(array_filter($names, static fn(string $name) => $name !== ''));
    }

    /** Null for none, or something that is no language code. */
    private function language(?Article $article, ArticleContent|string $content): ?string
    {
        $language = $this->request->language === Language::Ignore ? '' : $this->findLanguage($article, $content);
        return $language === '' || strlen($language) >= 7 ? null : $language;
    }

    private function findLanguage(?Article $article, ArticleContent|string $content): string
    {
        $mode = $this->request->language;
        $language = $article->language ?? $this->channel->language ?? '';
        $guess = $mode === Language::AlwaysGuess || ($mode === Language::GuessIfMissing && $language === '');
        if (!$guess || is_string($content)) {
            return $language;
        }
        $card = $article->card ?? [];
        $sample = ($card['og:title'] ?? '') . (isset($card['og:description']) ? ' ' . $card['og:description'] : '');
        return LanguageGuess::of($sample . mb_substr((string)$content->element->textContent, 0, 3000)) ?? $language;
    }

    private function addIdentifier(FeedItem $item, HtmlPage|MediaFile|NoPage $page, string $link): void
    {
        $url = $page instanceof NoPage ? $link : Urls::http(mb_check_encoding($page->url, 'UTF-8') ? $page->url : mb_convert_encoding($page->url, 'UTF-8', 'ISO-8859-1'));
        if ($url === '') {
            return;
        }
        $url = Urls::withoutTracking($url);
        $item->addElement('dc:identifier', $url);
        if ($this->request->effectiveUrl && !$page instanceof NoPage) {
            $item->setLink($url);
        }
    }

    private function addEnclosures(FeedItem $item, Entry $entry): void
    {
        $enclosures = $this->options->keep_enclosures ? $entry->item?->get_enclosures() : null;
        foreach ($enclosures ?? [] as $enclosure) {
            $this->addEnclosure($item, $enclosure);
        }
    }

    /** As Media RSS: http://search.yahoo.com/mrss */
    private function addEnclosure(FeedItem $item, \SimplePie\Enclosure $enclosure): void
    {
        foreach ((array)$enclosure->get_thumbnails() as $thumbnail) {
            $url = Urls::http($thumbnail);
            if ($url !== '') {
                $item->addElement('media:thumbnail', '', ['url' => $url]);
            }
        }
        $url = Urls::http($enclosure->get_link());
        if ($url !== '') {
            $item->addElement('media:content', '', ['url' => $url] + array_filter([
                'fileSize' => $enclosure->get_length(),
                'type' => $enclosure->get_type(),
                'medium' => $enclosure->get_medium(),
                'expression' => $enclosure->get_expression(),
                'bitrate' => $enclosure->get_bitrate(),
                'framerate' => $enclosure->get_framerate(),
                'samplingrate' => $enclosure->get_sampling_rate(),
                'channels' => $enclosure->get_channels(),
                'duration' => $enclosure->get_duration(),
                'height' => $enclosure->get_height(),
                'width' => $enclosure->get_width(),
                'lang' => $enclosure->get_language(),
            ], static fn(mixed $value) => (bool)$value));
        }
    }
}
