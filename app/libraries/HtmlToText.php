<?php
declare(strict_types=1);

/**
 * HTML to plain text for &content=text, and &content=text80 with the width to wrap at.
 *
 * It walks a parsed DOM and only ever emits text nodes, alt text and link targets, so no markup can survive into the
 * output whatever the input contains. Lines are wrapped at spaces; longer words, such as URLs, are left whole.
 */
final class HtmlToText
{
    private const int DEFAULT_WIDTH = 70;
    private const int MAX_DEPTH = 100;
    private const array SKIP = [
        'script', 'style', 'head', 'title', 'template', 'iframe', 'object', 'embed', 'svg', 'canvas', 'noscript', 'select',
        'textarea', 'audio', 'video', 'map',
    ];
    private const array BLOCK = [
        'p', 'div', 'section', 'article', 'header', 'footer', 'nav', 'aside', 'main', 'figure', 'figcaption', 'form', 'address',
        'dl', 'dt', 'dd', 'details', 'summary', 'fieldset', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'caption', 'h1', 'h2',
        'h3', 'h4', 'h5', 'h6',
    ];

    /** The finished blocks. */
    private string $done = '';
    /** The last one is an item of the list that we are in. */
    private bool $isAfterItem = false;
    /** The text of the current block. */
    private string $text = '';
    private bool $inPre = false;
    private int $quotes = 0;
    /** @var list<?int> the lists we are in: the number of the last item, or null if they are not numbered */
    private array $lists = [];
    /** The mark of a list item whose text has not started. */
    private string $mark = '';

    private function __construct(private readonly int $width)
    {
    }

    /** The width in "text" or "text<width>", the values of &content= that ask for plain text, or null for others. */
    public static function widthFromParameter(string $value): ?int
    {
        if (preg_match('/^text(\d{0,4})$/D', $value, $match) !== 1) {
            return null;
        }
        return clamp($match[1] === '' ? self::DEFAULT_WIDTH : (int)$match[1], 20, 500);
    }

    /** Plain text of an HTML fragment. */
    public static function convert(string $html, int $width = self::DEFAULT_WIDTH): string
    {
        $body = trim($html) === '' ? null : HtmlSanitizer::body(HtmlSanitizer::parse($html));
        return $body === null ? '' : self::fromNode($body, true, $width);
    }

    /** Plain text of a node from HtmlSanitizer::parse(), or of its children only if $inner. */
    public static function fromNode(Dom\Node $node, bool $inner, int $width = self::DEFAULT_WIDTH): string
    {
        $converter = new self(clamp($width, 20, 500));
        $inner ? $converter->children($node, 0) : $converter->node($node, 0);
        $converter->endBlock();
        return trim((string)preg_replace("/\n{3,}/", "\n\n", $converter->done));
    }

    /** The text of $element as it is, without what is never shown, such as styles. */
    public static function textOf(Dom\Element $element): string
    {
        /** @var Dom\Element $copy */
        $copy = $element->cloneNode(true);
        foreach ($copy->querySelectorAll(implode(', ', self::SKIP)) as $hidden) {
            $hidden->remove();
        }
        return (string)$copy->textContent;
    }

    private function children(Dom\Node $node, int $depth): void
    {
        foreach ($node->childNodes as $child) {
            $this->node($child, $depth);
        }
    }

    private function node(Dom\Node $node, int $depth): void
    {
        if ($node instanceof Dom\Text) {
            $this->text .= $this->inPre ? $node->data : preg_replace('/[ \t\r\n\f\x{00A0}]+/u', ' ', $node->data);
        } elseif ($node instanceof Dom\Element && !in_array(strtolower($node->localName), self::SKIP, true)) {
            $this->element($node, $depth);
        }
    }

    private function element(Dom\Element $element, int $depth): void
    {
        if ($depth >= self::MAX_DEPTH) { // keep the text, drop the structure
            $this->text .= self::oneLine(self::textOf($element));
            return;
        }
        $tag = strtolower($element->localName);
        match ($tag) {
            'br' => $this->text .= "\n",
            'img' => $this->image($element),
            'a' => $this->link($element, $depth),
            'td', 'th' => $this->cell($element, $depth),
            default => $this->structure($element, $tag, $depth),
        };
    }

    private function structure(Dom\Element $element, string $tag, int $depth): void
    {
        $isBlock = in_array($tag, self::BLOCK, true);
        match (true) {
            $tag === 'hr' => $this->block(fn() => $this->add(str_repeat('-', min($this->width, 40)), false)),
            $tag === 'pre' => $this->pre($element, $depth),
            $tag === 'blockquote' => $this->quote($element, $depth),
            $tag === 'ul', $tag === 'ol' => $this->list($element, $tag === 'ol', $depth),
            $tag === 'li' => $this->item($element, $depth),
            $isBlock => $this->block(fn() => $this->children($element, $depth + 1)),
            default => $this->children($element, $depth + 1),
        };
    }

    private function cell(Dom\Element $cell, int $depth): void
    {
        $this->children($cell, $depth + 1);
        $this->text .= ' ';
    }

    /** @param Closure(): void $write */
    private function block(Closure $write): void
    {
        $this->endBlock();
        $write();
        $this->endBlock();
    }

    private function image(Dom\Element $image): void
    {
        $alt = trim(self::oneLine((string)$image->getAttribute('alt')));
        $this->text .= $alt === '' ? '' : "[$alt]";
    }

    private function link(Dom\Element $link, int $depth): void
    {
        $start = strlen($this->text);
        $this->children($link, $depth + 1);
        $href = trim((string)$link->getAttribute('href'));
        $text = trim(substr($this->text, $start));
        // Only absolute http(s) targets are worth printing; skip when the text already is the URL.
        if (preg_match('!^https?://\S+$!i', $href) === 1 && $text !== '' && strcasecmp($text, $href) !== 0) {
            $this->text .= " [$href]";
        }
    }

    private function pre(Dom\Element $element, int $depth): void
    {
        $this->endBlock();
        $this->inPre = true;
        $this->children($element, $depth + 1);
        $this->endBlock();
        $this->inPre = false;
    }

    private function quote(Dom\Element $element, int $depth): void
    {
        $this->endBlock();
        $this->quotes++;
        $this->children($element, $depth + 1);
        $this->endBlock();
        $this->quotes--;
    }

    private function list(Dom\Element $list, bool $isNumbered, int $depth): void
    {
        $this->endBlock();
        $this->lists[] = $isNumbered ? 0 : null;
        $this->children($list, $depth + 1);
        $this->endBlock();
        array_pop($this->lists);
        $this->isAfterItem = $this->isAfterItem && $this->lists !== [];
    }

    private function item(Dom\Element $item, int $depth): void
    {
        $this->endBlock();
        if ($this->lists !== []) {
            $number = array_pop($this->lists);
            $this->lists[] = $number === null ? null : $number + 1;
            $this->mark = $number === null ? '* ' : $number + 1 . '. ';
        }
        $this->children($item, $depth + 1);
        $this->endBlock();
        $this->mark = '';
    }

    /** Wraps, quotes and indents the current text, and starts a new one. */
    private function endBlock(): void
    {
        $text = $this->inPre ? rtrim($this->text, "\r\n") : trim($this->text, " \n");
        $this->text = '';
        if (trim($text) === '') {
            return; // a mark stays for the text that follows, as in <li><p>
        }
        $indent = str_repeat('  ', max(0, count($this->lists) - 1));
        $hanging = $indent . str_repeat(' ', $this->mark !== '' ? strlen($this->mark) : ($this->lists === [] ? 0 : 2));
        $quote = str_repeat('> ', $this->quotes);
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            array_push($lines, ...($this->inPre ? [$line] : self::wrap(trim($line), max(10, $this->width - strlen($quote . $hanging)))));
        }
        $first = $this->mark === '' ? $hanging : $indent . $this->mark;
        $isItem = $this->mark !== '';
        $this->mark = '';
        $this->add(rtrim($quote . $first . implode("\n$quote$hanging", $lines)), $isItem);
    }

    /** Items of a list are on adjacent lines; everything else is a paragraph apart. */
    private function add(string $block, bool $isItem): void
    {
        $separator = $isItem && $this->isAfterItem ? "\n" : "\n\n";
        $this->done .= ($this->done === '' ? '' : $separator) . $block;
        $this->isAfterItem = $isItem;
    }

    /**
     * At spaces, by character count.
     *
     * @return list<string>
     */
    private static function wrap(string $line, int $width): array
    {
        $lines = [''];
        foreach (explode(' ', $line) as $word) {
            $last = array_last($lines);
            if ($last === '' || $word === '') {
                $lines[count($lines) - 1] .= $word;
            } elseif (mb_strlen("$last $word", 'UTF-8') <= $width) {
                $lines[count($lines) - 1] .= " $word";
            } else {
                $lines[] = $word;
            }
        }
        return $lines;
    }

    private static function oneLine(string $text): string
    {
        return (string)preg_replace('/\s+/u', ' ', $text);
    }
}
