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

    /** What &images=0 removes. */
    public const array IMAGES = ['figure', 'picture', 'img', 'figcaption'];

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

    /** Parses a page with the replacements that its site's rules make in the HTML. */
    public function read(string $html, string $url, ?SiteConfig $rules = null): Readability
    {
        return $this->parse(($rules ?? $this->configs->forPage($url, $html))->replaceStrings($html), $url);
    }

    public function extract(string $html, string $url): Article
    {
        $rules = $this->configs->forPage($url, $html);
        $readability = $this->read($html, $url, $rules);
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
            $article->date = self::time(is_string($found) ? $found : ($found[0] ?? null)?->textContent);
            if ($article->date !== null) {
                break;
            }
        }
        foreach ($rules->all('strip') as $expression) {
            $found = $xpaths->find($expression);
            foreach (is_array($found) ? $found : [] as $node) {
                self::remove($node);
            }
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
            return is_string($found) ? $found : self::takeText($found[0]);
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
            $language = trim((string)array_last(iterator_to_array($page->querySelectorAll('meta[name="DC.language"][content]'), false))?->getAttribute('content'));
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
        $body = $article->readability->createElement('div');
        foreach ($elements as $element) {
            if ($element->parentNode !== null && !$body->contains($element)) {
                $this->prune($article, $element, $rules);
                $body->appendChild($element);
            }
        }
        $article->body = $body->hasChildNodes() ? $body : null;
        return $article->body !== null;
    }

    /** Removes what does not look like content. */
    private function prune(Article $article, Dom\Element $body, SiteConfig $rules): void
    {
        if ($rules->is('prune')) {
            $article->readability->prepArticle($body);
        }
    }

    /**
     * Looks for what the rules did not find, unless they say not to. Each step sees the page as the one before left it:
     * a title that was found is no longer in it.
     */
    private function detect(Article $article, SiteConfig $rules, Dom\Document $page): void
    {
        $wants = static fn(string $part): bool => $article->lacks($part) && ($rules->all($part) === [] || $rules->is('autodetect_on_failure'));
        $hentry = $wants('title') || $wants('body') ? $page->querySelector('[class~="hentry"]') : null;
        if ($hentry !== null) {
            $this->detectInHentry($article, $hentry, $rules, $wants);
        }
        $this->detectContent($article, $page, $rules, $wants);
        $this->detectByMark($article, $page, $wants);
        if (!$rules->is('skip_json_ld')) {
            self::detectInJsonLd($article, $page, $wants);
        }
        $this->detectByReadability($article, $rules, $wants('title'), $wants('body'));
    }

    /**
     * Instapaper's class names, and Schema.org.
     *
     * @param Closure(string): bool $wants
     */
    private function detectContent(Article $article, Dom\Document $page, SiteConfig $rules, Closure $wants): void
    {
        $title = $wants('title') ? $page->querySelector('[class~="instapaper_title"]') : null;
        if ($title !== null) {
            $article->title = self::takeText($title);
        }
        $body = $wants('body') ? $page->querySelector('[class~="instapaper_body"]') : null;
        if ($body !== null) {
            $this->useAsBody($article, [$body], $rules);
        }
        if ($wants('body')) {
            $this->useIfNotEmpty($article, iterator_to_array($page->querySelectorAll('[itemprop="articleBody"]'), false), $rules);
        }
    }

    /**
     * Only if there is exactly one: several can mean several authors, or a page that lists several articles.
     *
     * @param Closure(string): bool $wants
     */
    private function detectByMark(Article $article, Dom\Document $page, Closure $wants): void
    {
        $one = static function (string $selector) use ($page): ?Dom\Element {
            $found = $page->querySelectorAll($selector);
            return $found->length === 1 ? $found->item(0) : null;
        };
        if ($wants('author')) {
            $article->authors = self::notBlank([(string)$one('a[rel~="author"]')?->textContent]);
        }
        if ($wants('date')) {
            $article->date = self::time($one('meta[property="article:published_time"][content]')?->getAttribute('content'))
                ?? self::time($one('time[pubdate]')?->textContent);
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

    /** @param Closure(string): bool $wants */
    private static function detectInJsonLd(Article $article, Dom\Document $page, Closure $wants): void
    {
        if (!$wants('title') && !$wants('author') && !$wants('date')) {
            return;
        }
        // The type can have a parameter: application/ld+json; charset=utf-8
        $scripts = array_values(array_filter(iterator_to_array($page->getElementsByTagName('script')), static fn(Dom\Element $script)
            => strtolower(trim(explode(';', (string)$script->getAttribute('type'))[0])) === 'application/ld+json'));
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
        $content = $article->readability->grabArticle();
        if ($title) {
            $article->title = $article->readability->title;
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
        $image = Urls::http($article->card['og:image'] ?? '');
        if ($rules->is('insert_detected_image') && $body->hasChildNodes() && $image !== '' && $body->getElementsByTagName('img')->length === 0) {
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
        if (in_array($body->localName, self::IMAGES, true)) {
            return $article->readability->createElement('div');
        }
        foreach (self::IMAGES as $tag) {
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

    /** The node's text, which is then only in one place: the node is removed, unless it is an attribute. */
    private static function takeText(Dom\Node $node): string
    {
        $text = (string)$node->textContent;
        if (!$node instanceof Dom\Attr) {
            self::remove($node);
        }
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
