<?php
declare(strict_types=1);

/**
 * Extracts the article from a page: by the site's rules, or else by the markup that sites use for it (hNews,
 * Instapaper, Schema.org, JSON-LD), or else by PHP Readability.
 *
 * @author Keyvan Minoukadeh
 * @copyright 2017 Keyvan Minoukadeh
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPL v3
 */
final class ContentExtractor
{
    /** The Open Graph properties and Twitter Card names read from <head>. Names with more colons are invalid in RSS. */
    private const array CARD = [
        'property' => ['og:title', 'og:type', 'og:url', 'og:image', 'og:description'],
        'name' => ['twitter:card', 'twitter:site', 'twitter:creator', 'twitter:description', 'twitter:title', 'twitter:image'],
    ];

    /** What sites mark for readers like this one: CSS selectors, by mark. */
    private const array MARKS = [
        'hentry' => '[class~="hentry"]',
        'instapaper_title' => '[class~="instapaper_title"]',
        'instapaper_body' => '[class~="instapaper_body"]',
        'articleBody' => '[itemprop="articleBody"]',
        'author' => 'a[rel~="author"]',
        'published_time' => 'meta[property="article:published_time"]',
        'pubdate' => 'time[pubdate]',
        'json_ld' => 'script[type*="application/ld+json" i]',
    ];

    /** @var array{string, Readability}|null the HTML of the page parsed last, and the result */
    private ?array $parsed = null;

    public function __construct(private readonly SiteConfigs $configs, private readonly bool $keepImages = true)
    {
    }

    /** Parses a page. extract() uses the result if it gets the same HTML. */
    public function parse(string $html, string $url): Readability
    {
        if ($this->parsed === null || $this->parsed[0] !== $html) {
            $this->parsed = [$html, new Readability($html, $url)];
        }
        return $this->parsed[1];
    }

    public function extract(string $html, string $url): Article
    {
        $rules = $this->configs->forPage($url, $html);
        $readability = $this->parse($rules->replaceStrings($html), $url);
        $this->parsed = null; // it is changed below
        $page = $readability->dom;
        $article = new Article($readability, Urls::baseOf($page, $url));

        $this->readHead($article, $page);
        $this->applyRules($article, $rules, new XPaths($page));
        $this->strip($page, $rules);
        $this->applyBodyRules($article, $rules, new XPaths($page));
        $this->detect($article, $rules, $page);
        if ($article->body !== null) {
            $this->tidyBody($article, $article->body, $rules);
        }
        return $article;
    }

    /** What the rules say about everything but the body. */
    private function applyRules(Article $article, SiteConfig $rules, XPaths $xpaths): void
    {
        $article->nextPage = $xpaths->link($rules->all('next_page_link'));
        $article->isNativeAd = array_any($rules->all('native_ad_clue'), $xpaths->matches(...));
        $article->title = self::titleByRules($rules->all('title'), $xpaths);
        $article->authors = self::authorsByRules($rules->all('author'), $xpaths);
        foreach ($rules->all('date') as $expression) {
            $found = $xpaths->find($expression);
            $article->date ??= self::time(is_string($found) ? $found : ($found[0] ?? null)?->textContent);
        }
        foreach ($rules->all('strip') as $expression) {
            $found = $xpaths->find($expression);
            array_map(self::remove(...), is_array($found) ? $found : []);
        }
    }

    /** @param list<string> $expressions */
    private static function titleByRules(array $expressions, XPaths $xpaths): ?string
    {
        foreach ($expressions as $expression) {
            $found = $xpaths->find($expression);
            if ($found === '' || $found === []) {
                continue;
            }
            Debug::log("Title matched (XPath: $expression)");
            return match (true) {
                is_string($found) => $found,
                $found[0] instanceof Dom\Element => self::takeText($found[0]),
                default => (string)$found[0]->textContent,
            };
        }
        return null;
    }

    /**
     * @param list<string> $expressions
     * @return list<string>
     */
    private static function authorsByRules(array $expressions, XPaths $xpaths): array
    {
        foreach ($expressions as $expression) {
            $found = $xpaths->find($expression);
            $nodes = is_string($found) ? [] : array_filter($found, static fn(Dom\Node $node) => $node->parentNode !== null);
            $authors = self::notBlank(is_string($found) ? [$found] : array_map(static fn(Dom\Node $node) => (string)$node->textContent, $nodes));
            if ($authors !== []) {
                Debug::log("Author matched (XPath: $expression)");
                return $authors;
            }
        }
        return [];
    }

    /** The language, and the Open Graph and Twitter Card properties. */
    private function readHead(Article $article, Dom\Document $page): void
    {
        $language = trim((string)$page->documentElement?->getAttribute('lang'));
        if ($language === '') {
            $meta = array_find(iterator_to_array($page->getElementsByTagName('meta')), static fn(Dom\Element $meta) => $meta->getAttribute('name') === 'DC.language');
            $language = trim((string)$meta?->getAttribute('content'));
        }
        $article->language = $language === '' ? null : $language;

        $cards = ['property' => [], 'name' => []];
        foreach ($page->getElementsByTagName('head')->item(0)?->getElementsByTagName('meta') ?? [] as $meta) {
            foreach (self::CARD as $attribute => $names) {
                $name = (string)$meta->getAttribute($attribute);
                if ($meta->hasAttribute('content') && in_array($name, $names, true)) {
                    $cards[$attribute][$name] ??= (string)$meta->getAttribute('content');
                }
            }
        }
        $article->card = $cards['property'] + $cards['name'];
    }

    /**
     * Removes what the rules name by a piece of an attribute, what is hidden or marked as not part of the article
     * (.entry-unrelated, .instapaper_ignore), and empty links.
     */
    private function strip(Dom\Document $page, SiteConfig $rules): void
    {
        $unwanted = ['[class~="entry-unrelated"]', '[class~="instapaper_ignore"]', '[style*="display:none"]'];
        foreach (self::quoted($rules->all('strip_id_or_class')) as $piece) {
            array_push($unwanted, "[class*=$piece]", "[id*=$piece]");
        }
        foreach (self::quoted($rules->all('strip_image_src')) as $piece) {
            $unwanted[] = "img[src*=$piece]";
        }
        foreach ($page->querySelectorAll(implode(', ', $unwanted)) as $element) {
            $element->remove();
        }
        foreach (iterator_to_array($page->getElementsByTagName('a')) as $link) {
            if ($link->firstElementChild === null && trim((string)$link->textContent, " \t\n\r") === '') {
                $link->remove();
            }
        }
    }

    /**
     * Pieces of attributes as strings in a CSS selector, without the quotes that some rules have.
     *
     * @param list<string> $pieces
     * @return array<string>
     */
    private static function quoted(array $pieces): array
    {
        $pieces = array_filter(str_replace(["'", '"'], '', $pieces), static fn(string $piece) => $piece !== '');
        return array_map(static fn(string $piece) => '"' . addcslashes($piece, '\\') . '"', $pieces);
    }

    private function applyBodyRules(Article $article, SiteConfig $rules, XPaths $xpaths): void
    {
        foreach ($rules->all('body') as $expression) {
            $found = $xpaths->find($expression);
            $elements = is_string($found) ? [] : array_values(array_filter($found, static fn(Dom\Node $node) => $node instanceof Dom\Element));
            if ($elements !== [] && $this->useAsBody($article, $elements, $rules)) {
                Debug::log("Body matched (XPath: $expression)");
                return;
            }
        }
    }

    /**
     * Makes the body of one element, or of several in a <div>, without those in another one of them.
     *
     * @param non-empty-list<Dom\Element> $elements
     * @return bool false if it is empty
     */
    private function useAsBody(Article $article, array $elements, SiteConfig $rules): bool
    {
        if (count($elements) === 1) {
            $article->body = $elements[0];
            $this->prune($article, $elements[0], $rules);
            return true;
        }
        $article->body = $body = $article->readability->createElement('div');
        foreach ($elements as $element) {
            $isInside = array_any(iterator_to_array($body->childNodes), static fn(Dom\Node $part) => $part->contains($element));
            if ($element->parentNode !== null && !$isInside) {
                $this->prune($article, $element, $rules);
                $body->appendChild($element);
            }
        }
        return $body->hasChildNodes();
    }

    /** Removes what does not look like content. */
    private function prune(Article $article, Dom\Element $body, SiteConfig $rules): void
    {
        if ($rules->is('prune')) {
            $article->readability->prepArticle($body);
        }
    }

    /** Looks for what the rules did not find, unless they say not to. */
    private function detect(Article $article, SiteConfig $rules, Dom\Document $page): void
    {
        $wants = static fn(string $part): bool => $article->lacks($part) && ($rules->all($part) === [] || $rules->is('autodetect_on_failure'));
        $marked = array_map(static fn(string $selector) => iterator_to_array($page->querySelectorAll($selector), false), self::MARKS);
        if ($marked['hentry'] !== [] && ($wants('title') || $wants('body'))) {
            $this->detectInHentry($article, $marked['hentry'][0], $rules, $wants);
        }
        $this->detectContent($article, $marked, $rules, $wants);
        $this->detectByMark($article, $marked, $wants);
        if (!$rules->is('skip_json_ld')) {
            self::detectInJsonLd($article, $marked['json_ld'], $wants);
        }
        $this->detectByReadability($article, $rules, $wants('title'), $wants('body'));
    }

    /**
     * @param array<key-of<self::MARKS>, list<Dom\Element>> $marked
     * @param Closure(string): bool $wants
     */
    private function detectContent(Article $article, array $marked, SiteConfig $rules, Closure $wants): void
    {
        if ($marked['instapaper_title'] !== [] && $wants('title')) {
            $article->title = self::takeText($marked['instapaper_title'][0]);
        }
        if ($marked['instapaper_body'] !== [] && $wants('body')) {
            $this->useAsBody($article, [$marked['instapaper_body'][0]], $rules);
        }
        if ($wants('body')) {
            $this->useIfNotEmpty($article, $marked['articleBody'], $rules);
        }
    }

    /**
     * Only if there is exactly one: several can mean several authors, or a page that lists several articles.
     *
     * @param array<key-of<self::MARKS>, list<Dom\Element>> $marked
     * @param Closure(string): bool $wants
     */
    private function detectByMark(Article $article, array $marked, Closure $wants): void
    {
        $one = static fn(string $mark): ?Dom\Element => count($marked[$mark]) === 1 ? $marked[$mark][0] : null;
        $author = trim((string)$one('author')?->textContent);
        if ($author !== '' && $wants('author')) {
            $article->authors = [$author];
        }
        if ($wants('date')) {
            $article->date = self::time($one('published_time')?->getAttribute('content')) ?? self::time($one('pubdate')?->textContent);
        }
    }

    /**
     * hNews: http://microformats.org/wiki/hnews
     *
     * @param Closure(string): bool $wants
     */
    private function detectInHentry(Article $article, Dom\Element $hentry, SiteConfig $rules, Closure $wants): void
    {
        if ($wants('title')) {
            $title = $hentry->querySelector('[class~="entry-title"]');
            $article->title = $title === null ? null : self::takeText($title);
        }
        if ($wants('date')) {
            $article->date = self::time($hentry->querySelector('time[pubdate], abbr[class~="published"]')?->textContent);
        }
        if ($wants('author')) {
            $card = $hentry->querySelector('[class~="vcard"][class~="author"], [class~="vcard"][class~="byline"]');
            $article->authors = $card === null ? [] : self::namesInCard($card);
        }
        if ($wants('body')) {
            // If several elements are marked entry-content, all of them are the content.
            $this->useIfNotEmpty($article, iterator_to_array($hentry->querySelectorAll('[class~="entry-content"]'), false), $rules);
        }
    }

    /** @return list<string> */
    private static function namesInCard(Dom\Element $card): array
    {
        $names = iterator_to_array($card->querySelectorAll('[class~="fn"]'));
        return self::notBlank(array_map(static fn(Dom\Element $e) => (string)$e->textContent, $names === [] ? [$card] : $names));
    }

    /**
     * @param array<string> $texts
     * @return list<string>
     */
    private static function notBlank(array $texts): array
    {
        return array_values(array_filter(array_map(trim(...), $texts), static fn(string $text) => $text !== ''));
    }

    /**
     * Some sites mark an empty element, and have the content elsewhere.
     *
     * @param list<Dom\Element> $elements
     */
    private function useIfNotEmpty(Article $article, array $elements, SiteConfig $rules): void
    {
        $isEmpty = count($elements) === 1 && $elements[0]->localName !== 'img' && trim((string)$elements[0]->textContent) === '';
        if ($elements !== [] && !$isEmpty) {
            $this->useAsBody($article, $elements, $rules);
        }
    }

    /**
     * @param list<Dom\Element> $scripts
     * @param Closure(string): bool $wants
     */
    private static function detectInJsonLd(Article $article, array $scripts, Closure $wants): void
    {
        if ($scripts === [] || (!$wants('title') && !$wants('author') && !$wants('date'))) {
            return;
        }
        $found = JsonLd::extract(array_map(static fn(Dom\Element $script) => (string)$script->textContent, $scripts));
        $article->title = $wants('title') ? $found['title'] : $article->title;
        $article->authors = $wants('author') ? $found['authors'] : $article->authors;
        $article->date = $wants('date') ? $found['date'] : $article->date;
    }

    private function detectByReadability(Article $article, SiteConfig $rules, bool $title, bool $body): void
    {
        if (!$title && !$body) {
            return;
        }
        Debug::log('Using Readability');
        // It changes the page, so take the body out first.
        $article->body = $article->body === null ? null : self::copy($article->body);
        $content = $article->readability->init();
        if ($title) {
            $article->title = (string)$article->readability->getTitle()?->textContent;
        }
        if ($body && $content !== null) {
            $article->body = $content->childNodes->length === 1 ? $content->firstElementChild ?? $content : $content;
            $this->prune($article, $article->body, $rules);
        }
    }

    /** Removes what the feed does not need, and fixes the images. */
    private function tidyBody(Article $article, Dom\Element $body, SiteConfig $rules): void
    {
        $article->readability->removeScripts($body);
        $first = $body->firstElementChild;
        if ($first !== null && preg_match('/^h[1-6]$/', $first->localName) === 1 && self::isSame((string)$first->textContent, (string)$article->title)) {
            $first->remove();
        }
        self::showLazyImages($body);
        if (!$this->keepImages) {
            $article->body = self::withoutImages($article, $body);
            return;
        }
        $image = $article->card['og:image'] ?? '';
        if ($rules->is('insert_detected_image') && $body->hasChildNodes() && str_starts_with($image, 'http') && $body->getElementsByTagName('img')->length === 0) {
            $img = $article->readability->createElement('img');
            $img->setAttribute('src', $image);
            $img->setAttribute('class', 'ff-og-image-inserted');
            $div = $article->readability->createElement('div');
            $div->appendChild($img);
            $body->prepend($div);
        }
    }

    private static function isSame(string $heading, string $title): bool
    {
        return $title !== '' && strtolower(trim($heading)) === strtolower(trim($title));
    }

    /** Images whose real address is in data-lazy-src (or in a <noscript> after them) or data-src, for a script to load. */
    private static function showLazyImages(Dom\Element $body): void
    {
        foreach (iterator_to_array($body->getElementsByTagName('img')) as $image) {
            $noscript = $image->nextSibling;
            if (!$image->hasAttribute('data-lazy-src')) {
                continue;
            }
            if ($noscript instanceof Dom\Element && $noscript->localName === 'noscript' && $noscript->hasChildNodes()) {
                $noscript->replaceWith(...iterator_to_array($noscript->childNodes));
                $image->remove();
                continue;
            }
            $image->setAttribute('src', (string)$image->getAttribute('data-lazy-src'));
            $image->removeAttribute('data-lazy-src');
        }
        foreach ($body->getElementsByTagName('img') as $image) {
            $real = (string)$image->getAttribute('data-src');
            // No src, or a placeholder.
            if (trim($real) !== '' && preg_match('/^\s*$|data:image|\.gif/', (string)$image->getAttribute('src')) === 1) {
                $image->setAttribute('src', $real);
                $image->removeAttribute('data-src');
            }
        }
    }

    private static function withoutImages(Article $article, Dom\Element $body): Dom\Element
    {
        $tags = ['figure', 'picture', 'img', 'figcaption'];
        if (in_array($body->localName, $tags, true)) {
            return $article->readability->createElement('div');
        }
        foreach ($tags as $tag) {
            foreach (iterator_to_array($body->getElementsByTagName($tag)) as $element) {
                $element->remove();
            }
        }
        return $body;
    }

    private static function copy(Dom\Element $element): Dom\Element
    {
        $copy = $element->cloneNode(true);
        return $copy instanceof Dom\Element ? $copy : $element;
    }

    /** The element's text, which is then only in one place: the element is removed. */
    private static function takeText(Dom\Element $element): string
    {
        $text = (string)$element->textContent;
        $element->remove();
        return $text;
    }

    private static function time(?string $text): ?int
    {
        $time = strtotime(trim((string)$text, "; \t\n\r\0\x0B"));
        return $time === false || $time === 0 ? null : $time;
    }

    private static function remove(Dom\Node $node): void
    {
        if ($node instanceof Dom\Attr) {
            $node->ownerElement?->removeAttributeNode($node);
        } else {
            $node->parentNode?->removeChild($node);
        }
    }
}
