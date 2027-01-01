<?php
declare(strict_types=1);

/**
 * Finds the article in a page, as Arc90's Readability does: PHP Readability, a port of readability.js 1.7.1.
 *
 * Original: http://lab.arc90.com/experiments/readability/, http://code.google.com/p/arc90labs-readability
 * Ported by: Keyvan Minoukadeh, http://www.keyvan.net (2017-02-05)
 * License: Apache License, Version 2.0 (text: ../../LICENSE-Apache-2.0.txt)
 *
 * The original works in a browser. This one cannot tell what CSS or scripts show or hide, and only finds the article and
 * cleans it up. It also keeps more images, and YouTube and Vimeo videos.
 *
 * Changed in this fork (https://github.com/sinerova/fivefilters-full-text-rss-docker):
 * 2026-11-26: no conversion to HTML entities, which PHP 8.2 deprecates.
 * 2026-12-10: works on a Dom\HTMLDocument, whose elements are in no namespace (see HtmlSanitizer::parse()), and changes
 *   it only with DOM operations, where the original assigns innerHTML.
 * 2027-01-01: rewritten with types and in smaller functions, with the same results. Options that nothing changed, the
 *   debug output and the page that the original shows the article in are gone.
 */
final class Readability
{
    private const string UNLIKELY = '/combx|comment|community|disqus|extra|foot|header|menu|remark|rss|shoutbox|sidebar|sponsor|ad-break|agegate|pagination|pager|popup/i';
    private const string MAYBE = '/and|article|body|column|main|shadow/i';
    private const string POSITIVE = '/article|body|content|entry|hentry|main|page|attachment|pagination|post|text|blog|story/i';
    private const string NEGATIVE = '/combx|comment|com-|contact|foot|footer|_nav|footnote|masthead|media|meta|outbrain|promo|related|scroll|shoutbox|sidebar|sponsor|shopping|tags|tool|widget/i';
    private const string VIDEO = '!//(player\.|www\.)?(youtube\.com|vimeo\.com|viddler\.com|soundcloud\.com|twitch\.tv|openload\.co)!i';
    private const string NO_FOOTNOTE = '/^\s*(\[?[a-z0-9]{1,2}\]?|^|edit|citation needed)\s*$/i';
    /** The names of block elements start like this (and so do others, such as abbr, article and picture). */
    private const string BLOCK = '(?:a|blockquote|dl|div|img|ol|p|pre|table|ul)';
    /** Points for the element that holds the text. */
    private const array POINTS = [
        'div' => 5, 'pre' => 3, 'td' => 3, 'blockquote' => 3,
        'address' => -3, 'ol' => -3, 'ul' => -3, 'dl' => -3, 'dd' => -3, 'dt' => -3, 'li' => -3, 'form' => -3,
        'h1' => -5, 'h2' => -5, 'h3' => -5, 'h4' => -5, 'h5' => -5, 'h6' => -5, 'th' => -5,
    ];
    private const string SPACE = " \t\n\x0B\f\r";

    public readonly Dom\HTMLDocument $dom;
    /** The page's title without the name of the site, once grabArticle() was called. */
    public private(set) string $title = '';
    /** Each pass is less strict: 1 keeps what looks unlikely, 2 ignores names of classes, 3 keeps what looks fishy. */
    private int $pass = 0;

    public function __construct(string $html, private readonly string $url)
    {
        // Two or more <br> are a new paragraph. (Possessive: no limit to their number.)
        $html = (string)preg_replace('/(?:<br[^>]*+>[ \n\r\t]*+){2,}+/i', '</p><p>', $html);
        $this->dom = HtmlSanitizer::parse((string)preg_replace('/<(\/?)font[^>]*>/i', '<$1span>', $html));
    }

    /** Creates an element in no namespace, like the parsed ones. (XPath does not find others.) */
    public function createElement(string $name): Dom\Element
    {
        return $this->dom->createElementNS(null, $name);
    }

    /** The article, or null if none was found. It is taken out of the page, and the rest of the page is changed. */
    public function grabArticle(): ?Dom\Element
    {
        $root = $this->dom->documentElement;
        if ($root === null) {
            return null;
        }
        $this->removeScripts($this->dom);
        $body = $this->dom->getElementsByTagName('body')->item(0);
        if ($body === null) { // a page of frames
            $body = $this->createElement('body');
            $root->appendChild($body);
        }
        $original = $body->cloneNode(true);
        $body->setAttribute('id', 'readabilityBody');
        self::removeAll($this->dom->querySelectorAll('style'));
        $this->title = $this->findTitle();

        for ($page = $this->dom; $this->pass < 4; $this->pass++) {
            $article = $this->grabFrom($page);
            if (strlen(self::textOf($article)) >= 250) {
                return $article;
            }
            $body->replaceChildren(...iterator_to_array($original->cloneNode(true)->childNodes));
            $page = $body;
        }
        return null;
    }

    private function findTitle(): string
    {
        $whole = self::normalText($this->dom->getElementsByTagName('title')->item(0));
        $headings = $this->dom->getElementsByTagName('h1');
        $title = trim(match (true) {
            preg_match('/ [\|\-] /', $whole) === 1 => self::withoutSite($whole, '/(.*)[\|\-] .*/', '/[^\|\-]*[\|\-](.*)/'),
            str_contains($whole, ': ') => self::withoutSite($whole, '/.*:(.*)/', '/[^:]*[:](.*)/'),
            (strlen($whole) > 150 || strlen($whole) < 15) && $headings->length === 1 => self::normalText($headings->item(0)),
            default => $whole,
        });
        return substr_count($title, ' ') < 4 ? $whole : $title;
    }

    /** What $pattern finds in the title, or $other if that is less than three words. */
    private static function withoutSite(string $title, string $pattern, string $other): string
    {
        $part = (string)preg_replace($pattern, '$1', $title);
        return substr_count($part, ' ') < 2 ? (string)preg_replace($other, '$1', $title) : $part;
    }

    /** Most likely content, with what belongs to it, in a <div>. */
    private function grabFrom(Dom\HTMLDocument|Dom\Element $page): Dom\Element
    {
        $top = $this->best($this->candidates($this->paragraphs($page)));
        if ($top === null || $top->localName === 'body') {
            $top = $this->wholePage($page instanceof Dom\Element ? $page : $page->documentElement);
        }
        $article = $this->createElement('div');
        $article->setAttribute('id', 'readability-content');
        $threshold = max(10, (int)$top->getAttribute('readability') * 0.2);
        foreach (iterator_to_array($top->parentNode->childNodes ?? []) as $sibling) {
            if ($sibling instanceof Dom\Element && self::belongsTo($top, $sibling, $threshold)) {
                $block = $this->asBlock($sibling);
                $block->removeAttribute('class');
                $article->appendChild($block);
            }
        }
        $this->prepArticle($article);
        return $article;
    }

    /**
     * Removes what is unlikely to be content, makes paragraphs of text that is in a <div>, and gives all paragraphs.
     *
     * @return list<Dom\Element>
     */
    private function paragraphs(Dom\HTMLDocument|Dom\Element $page): array
    {
        $paragraphs = [];
        $element = $page->firstElementChild;
        while ($element !== null) {
            if ($this->pass < 1 && self::isUnlikely($element)) {
                $next = self::after($element, $page);
                $element->remove();
                $element = $next;
                continue;
            }
            $element = $element->localName === 'div' ? $this->withParagraphs($element) : $element;
            if (in_array($element->localName, ['p', 'td', 'pre'], true)) {
                $paragraphs[] = $element;
            }
            $element = $element->firstElementChild ?? self::after($element, $page);
        }
        return $paragraphs;
    }

    private static function isUnlikely(Dom\Element $element): bool
    {
        $names = $element->getAttribute('class') . $element->getAttribute('id');
        return $element->localName !== 'body' && preg_match(self::UNLIKELY, $names) === 1 && preg_match(self::MAYBE, $names) !== 1;
    }

    /** The next element in $page that is not in $element. */
    private static function after(Dom\Element $element, Dom\Node $page): ?Dom\Element
    {
        for ($node = $element; $node instanceof Dom\Element && $node !== $page; $node = $node->parentNode) {
            if ($node->nextElementSibling !== null) {
                return $node->nextElementSibling;
            }
        }
        return null;
    }

    /** A <p> in place of a <div> without blocks, or else the <div> with its text in paragraphs. */
    private function withParagraphs(Dom\Element $div): Dom\Element
    {
        if (!self::hasBlock($div)) {
            $p = $this->createElement('p');
            $p->append(...iterator_to_array($div->childNodes));
            $div->replaceWith($p);
            return $p;
        }
        foreach (iterator_to_array($div->childNodes) as $node) {
            if ($node instanceof Dom\Text) {
                $p = $this->createElement('p');
                $p->textContent = $node->data;
                $p->setAttribute('style', 'display: inline;');
                $p->setAttribute('class', 'readability-styled');
                $node->replaceWith($p);
            }
        }
        return $div;
    }

    /** True if there is a block in $element, also one in a comment. */
    private static function hasBlock(Dom\Element $element): bool
    {
        $nodes = iterator_to_array($element->childNodes, false);
        while ($nodes !== []) { // not recursive: elements can be nested too deeply for that
            $node = array_pop($nodes);
            $isBlock = match (true) {
                $node instanceof Dom\Element => preg_match('/^' . self::BLOCK . '/i', $node->localName) === 1,
                $node instanceof Dom\Comment => preg_match('/<' . self::BLOCK . '/i', $node->data) === 1,
                default => false,
            };
            if ($isBlock) {
                return true;
            }
            array_push($nodes, ...$node->childNodes);
        }
        return false;
    }

    /**
     * The elements with paragraphs in them, with points for the text: for its length and its commas.
     *
     * @param list<Dom\Element> $paragraphs
     * @return list<Dom\Element>
     */
    private function candidates(array $paragraphs): array
    {
        $candidates = [];
        foreach ($paragraphs as $paragraph) {
            $text = self::normalText($paragraph);
            $parent = $paragraph->parentNode;
            if (!$parent instanceof Dom\Element || strlen($text) < 25) {
                continue;
            }
            $points = 2 + substr_count($text, ',') + min(intdiv(strlen($text), 100), 3);
            foreach ([[$parent, $points], [$parent->parentNode, $points / 2]] as [$element, $share]) {
                if (!$element instanceof Dom\Element) {
                    continue;
                }
                if (!$element->hasAttribute('readability')) {
                    $this->rate($element);
                    $candidates[] = $element;
                }
                $element->setAttribute('readability', (string)((float)$element->getAttribute('readability') + $share));
            }
        }
        return $candidates;
    }

    /** Gives an element its first points. */
    private function rate(Dom\Element $element): void
    {
        $element->setAttribute('readability', (string)((self::POINTS[$element->localName] ?? 0) + $this->weight($element)));
    }

    /**
     * The candidate with the most points, after taking off some for links.
     *
     * @param list<Dom\Element> $candidates
     */
    private function best(array $candidates): ?Dom\Element
    {
        $best = null;
        foreach ($candidates as $candidate) {
            $points = (float)$candidate->getAttribute('readability') * (1 - self::linkDensity($candidate)) + 0.0; // not "-0"
            $candidate->setAttribute('readability', (string)$points);
            if ($best === null || $points > (int)$best->getAttribute('readability')) {
                $best = $candidate;
            }
        }
        return $best;
    }

    /** All of the page in a <div>, as copies: the <body> itself must not be in the article. */
    private function wholePage(?Dom\Element $root): Dom\Element
    {
        $div = $this->createElement('div');
        self::copyInto($div, $root);
        $root?->replaceChildren($div);
        $this->rate($div);
        return $div;
    }

    /** True for the best candidate, and for a sibling with as many points as $threshold, or a paragraph of text. */
    private static function belongsTo(Dom\Element $top, Dom\Element $sibling, float $threshold): bool
    {
        $class = (string)$top->getAttribute('class');
        $bonus = $class !== '' && $sibling->getAttribute('class') === $class ? (int)$top->getAttribute('readability') * 0.2 : 0;
        if ($sibling === $top || ($sibling->hasAttribute('readability') && (int)$sibling->getAttribute('readability') + $bonus >= $threshold)) {
            return true;
        }
        if ($sibling->localName !== 'p') {
            return false;
        }
        $text = self::normalText($sibling);
        $density = self::linkDensity($sibling);
        return strlen($text) > 80 ? $density < 0.25 : strlen($text) < 80 && $density === 0.0 && preg_match('/\.( |$)/', $text) === 1;
    }

    /** The element, or else a <div> with a copy of its content, so that it is not cleaned up as, say, a form. */
    private function asBlock(Dom\Element $element): Dom\Element
    {
        if (in_array($element->localName, ['div', 'p'], true)) {
            return $element;
        }
        $div = $this->createElement('div');
        $div->setAttribute('id', (string)$element->getAttribute('id'));
        self::copyInto($div, $element);
        return $div;
    }

    private static function copyInto(Dom\Element $target, ?Dom\Element $source): void
    {
        foreach ($source->childNodes ?? [] as $node) {
            $target->appendChild($node->cloneNode(true));
        }
    }

    /** Cleans up an article: no styles, forms, objects, headings that are not about it, and so on. */
    public function prepArticle(Dom\Element $article): void
    {
        foreach ($article->getElementsByTagName('*') as $element) {
            $element->removeAttribute('style');
        }
        self::joinBreaks($article);
        foreach (iterator_to_array($article->getElementsByTagName('p')) as $p) {
            if ($p->getAttribute('class') === 'readability-styled') {
                $p->replaceWith((string)$p->textContent); // see withParagraphs()
            }
        }
        $this->cleanConditionally($article, 'form');
        $this->clean($article, 'object');
        $this->clean($article, 'h1');
        $this->clean($article, 'iframe');
        $this->cleanHeadings($article);
        foreach (['table', 'ul', 'div'] as $name) {
            $this->cleanConditionally($article, $name);
        }
        foreach (array_reverse(iterator_to_array($article->getElementsByTagName('p'))) as $p) {
            if (self::textOf($p) === '' && $p->querySelector('img, embed, object, iframe') === null) {
                $p->remove();
            }
        }
        self::removeBreaksBeforeParagraphs($article);
    }

    private function cleanHeadings(Dom\Element $article): void
    {
        foreach (array_reverse(iterator_to_array($article->getElementsByTagName('h2'))) as $heading) {
            if ($this->weight($heading) < 0 || self::linkDensity($heading) > 0.33) {
                $heading->remove();
            }
        }
    }

    /** Makes one <br> of several with only white space between them, and removes the white space after it. */
    private static function joinBreaks(Dom\Element $article): void
    {
        foreach (iterator_to_array($article->getElementsByTagName('br')) as $br) {
            if ($br->parentNode === null || $br->hasAttributes()) {
                continue; // one removed below, or one that the original does not match
            }
            while ($br->nextSibling !== null && self::isBreakOrSpace($br->nextSibling)) {
                $br->parentNode->removeChild($br->nextSibling);
            }
            if ($br->nextSibling instanceof Dom\Text) {
                $br->nextSibling->data = ltrim($br->nextSibling->data, self::SPACE);
            }
        }
    }

    private static function isBreakOrSpace(Dom\Node $node): bool
    {
        return match (true) {
            $node instanceof Dom\Text => ltrim($node->data, self::SPACE) === '',
            $node instanceof Dom\Element => $node->localName === 'br' && !$node->hasAttributes(),
            default => false,
        };
    }

    /** Removes a <br>, and the white space after it, before a <p> (or another element whose name starts with p). */
    private static function removeBreaksBeforeParagraphs(Dom\Element $article): void
    {
        foreach (iterator_to_array($article->getElementsByTagName('br')) as $br) {
            $gap = [$br];
            $next = $br->nextSibling;
            while ($next instanceof Dom\Text && ltrim($next->data, self::SPACE) === '') {
                $gap[] = $next;
                $next = $next->nextSibling;
            }
            if ($next instanceof Dom\Element && str_starts_with($next->localName, 'p')) {
                self::removeAll($gap);
            }
        }
    }

    /** Removes all elements $name, except videos. */
    public function clean(Dom\Element $article, string $name): void
    {
        foreach (array_reverse(iterator_to_array($article->getElementsByTagName($name))) as $element) {
            $isVideo = in_array($name, ['iframe', 'object'], true)
                && preg_match(self::VIDEO, implode('|', array_map(static fn(Dom\Attr $attribute) => $attribute->value, iterator_to_array($element->attributes, false))) . '|' . $element->innerHTML) === 1;
            if (!$isVideo) {
                $element->remove();
            }
        }
    }

    /** Removes the elements $name that look fishy. */
    private function cleanConditionally(Dom\Element $article, string $name): void
    {
        if ($this->pass > 2) {
            return;
        }
        foreach (array_reverse(iterator_to_array($article->getElementsByTagName($name))) as $element) {
            $weight = $this->weight($element);
            if ($weight + (int)$element->getAttribute('readability') < 0 || self::isFishy($element, $weight)) {
                $element->remove();
            }
        }
    }

    /** Judges an element with few commas by its text, its links and what else is in it. */
    private static function isFishy(Dom\Element $element, int $weight): bool
    {
        $text = self::normalText($element);
        if (substr_count($text, ',') >= 10) {
            return false;
        }
        $count = static fn(string $name): int => $element->getElementsByTagName($name)->length;
        $videos = count(array_filter(
            iterator_to_array($element->querySelectorAll('embed, iframe'), false),
            static fn(Dom\Element $embed) => preg_match(self::VIDEO, (string)$embed->getAttribute('src')) === 1,
        ));
        $paragraphs = $count('p');
        $images = $count('img');
        $density = self::linkDensity($element, $text);
        return in_array(true, [
            $images > max($paragraphs, 4),
            $element->localName !== 'ul' && $count('li') - 100 > $paragraphs,
            $count('input') > intdiv($paragraphs, 3), // a form
            strlen($text) < 10 && $videos === 0 && ($images === 0 || $images > 2),
            $density > ($weight < 25 ? 0.2 : 0.5) && ($weight < 25 || $count('a') > 2), // mostly links
            $videos > 3,
        ], true);
    }

    /** Points for the names of an element's class and id, good or bad. */
    private function weight(Dom\Element $element): int
    {
        if ($this->pass > 1) {
            return 0;
        }
        $names = [(string)$element->getAttribute('class'), (string)$element->getAttribute('id')];
        return 25 * (count((array)preg_grep(self::POSITIVE, $names)) - count((array)preg_grep(self::NEGATIVE, $names)));
    }

    /** How much of the text is links, from 0 to 1. */
    private static function linkDensity(Dom\Element $element, ?string $text = null): float
    {
        $length = strlen($text ?? self::normalText($element));
        $inLinks = 0;
        foreach ($length === 0 ? [] : $element->getElementsByTagName('a') as $link) {
            $inLinks += strlen(self::normalText($link));
        }
        return $inLinks / max($length, 1);
    }

    private static function textOf(?Dom\Node $node): string
    {
        return trim((string)$node?->textContent);
    }

    /** The text with single spaces. */
    private static function normalText(?Dom\Node $node): string
    {
        return (string)preg_replace('/\s{2,}/', ' ', self::textOf($node));
    }

    public function removeScripts(Dom\HTMLDocument|Dom\Element $page): void
    {
        self::removeAll($page->querySelectorAll('script'));
    }

    /** @param iterable<Dom\Element|Dom\Text> $nodes not a live list */
    private static function removeAll(iterable $nodes): void
    {
        foreach ($nodes as $node) {
            $node->remove();
        }
    }

    /**
     * Lists the article's links at its end, and numbers them.
     *
     * @see http://www.roughtype.com/archives/2010/05/experiments_in.php
     */
    public function addFootnotes(Dom\Element $article): void
    {
        $list = $this->createElement('ol');
        $list->setAttribute('id', 'readability-footnotes-list');
        $number = 0;
        foreach (iterator_to_array($article->getElementsByTagName('a')) as $link) {
            $text = self::normalText($link);
            if (str_contains((string)$link->getAttribute('class'), 'readability-DoNotFootnote') || preg_match(self::NO_FOOTNOTE, $text) === 1) {
                continue;
            }
            $number++;
            $list->appendChild($this->footnote($link, $text, $number));
            $reference = $this->link("#readabilityFootnoteLink-$number", ['class' => 'readability-DoNotFootnote', 'style' => 'color: inherit;']);
            $reference->append($this->superscript("[$number]"));
            $link->after($reference);
            $link->setAttribute('style', 'color: inherit; text-decoration: none;');
            $link->setAttribute('name', "readabilityLink-$number");
        }
        if ($number > 0) {
            $notes = $this->createElement('div');
            $notes->setAttribute('id', 'readability-footnotes');
            $notes->appendChild($this->createElement('h3'))->textContent = 'References';
            $notes->appendChild($list);
            $article->appendChild($notes);
        }
    }

    /** A link back to $link in the article, a copy of it, and the host it goes to. */
    private function footnote(Dom\Element $link, string $text, int $number): Dom\Element
    {
        $back = $this->link("#readabilityLink-$number", ['title' => 'Jump to Link in Article']);
        $back->textContent = '^';
        /** @var Dom\Element $copy */
        $copy = $link->cloneNode();
        $title = (string)$link->getAttribute('title');
        $copy->textContent = $title === '' ? $text : $title;
        $copy->setAttribute('name', "readabilityFootnoteLink-$number");
        $note = $this->createElement('li');
        $note->append($this->superscript($back), ' ', $copy);
        $host = (string)parse_url((string)$link->getAttribute('href'), PHP_URL_HOST);
        $host = $host === '' ? (string)parse_url($this->url, PHP_URL_HOST) : $host;
        if ($host !== '') {
            $note->appendChild($this->createElement('small'))->textContent = " ($host)";
        }
        return $note;
    }

    /** @param array<string, string> $attributes */
    private function link(string $href, array $attributes): Dom\Element
    {
        $link = $this->createElement('a');
        foreach (['href' => $href] + $attributes as $name => $value) {
            $link->setAttribute($name, $value);
        }
        return $link;
    }

    private function superscript(Dom\Element|string $content): Dom\Element
    {
        $sup = $this->createElement('sup');
        $sup->append($content);
        $small = $this->createElement('small');
        $small->appendChild($sup);
        return $small;
    }
}
