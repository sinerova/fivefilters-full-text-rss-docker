<?php
declare(strict_types=1);

/** An article's content, ready for the feed: $element, or only what is in it. */
final readonly class ArticleContent
{
    /** Elements that only hold the content. Others are part of it, as with the site rule body: //img[@id='feature'] */
    private const array CONTAINERS = ['div', 'article', 'section', 'header', 'footer'];

    private function __construct(public Dom\Element $element, public bool $onlyInside)
    {
    }

    /**
     * @param Dom\Element $body of $article
     * @param list<Article> $nextPages
     */
    public static function of(Article $article, Dom\Element $body, array $nextPages, string $url, Links $links, bool $absolute): self
    {
        self::append($body, $nextPages, $absolute);
        $article->readability->clean($body, 'select');
        if ($absolute) {
            Urls::makeAbsolute($body, $article->base);
        }
        if ($links === Links::Footnotes && !str_contains($url, 'wikipedia.org')) {
            $article->readability->addFootnotes($body);
        }
        $body->normalize();
        self::removeBlankText($body);
        $body = self::unwrap($body);
        self::removeEmptyParagraphs($body);
        $isOnlyALink = $links === Links::Remove && $body->localName === 'a';
        if ($links === Links::Remove) {
            self::removeLinks($body);
        }
        return new self($body, $isOnlyALink || in_array($body->localName, [...self::CONTAINERS, 'li', 'td'], true));
    }

    private static function removeBlankText(Dom\Element $body): void
    {
        foreach (iterator_to_array($body->childNodes) as $node) {
            if ($node instanceof Dom\Text && trim($node->data) === '') {
                $node->remove();
            }
        }
    }

    /** @param list<Article> $pages */
    private static function append(Dom\Element $body, array $pages, bool $absolute): void
    {
        foreach ($pages as $page) {
            if ($page->body === null) {
                continue;
            }
            if ($absolute) {
                Urls::makeAbsolute($page->body, $page->base);
            }
            $copy = $body->ownerDocument?->importNode($page->body, true);
            if ($copy !== null) {
                $body->appendChild($copy);
            }
        }
    }

    /** <div><div><p>text</p></div></div> is <p>text</p> */
    private static function unwrap(Dom\Element $body): Dom\Element
    {
        while ($body->childNodes->length === 1 && $body->firstElementChild !== null && in_array($body->localName, self::CONTAINERS, true)) {
            $body = $body->firstElementChild;
        }
        return $body;
    }

    private static function removeEmptyParagraphs(Dom\Element $body): void
    {
        foreach (iterator_to_array($body->getElementsByTagName('p')) as $p) {
            if (!$p->hasAttributes() && $p->firstElementChild === null && preg_match('/^[\s\h\v]*$/u', (string)$p->textContent) === 1) {
                $p->remove();
            }
        }
    }

    private static function removeLinks(Dom\Element $body): void
    {
        foreach (iterator_to_array($body->getElementsByTagName('a')) as $link) {
            $link->replaceWith(...iterator_to_array($link->childNodes));
        }
    }

    /** The first words, from its first paragraphs, or from all of it if there are none (or it is one). */
    public function start(): string
    {
        $text = '';
        $paragraphs = $this->element->getElementsByTagName('p');
        foreach ($paragraphs->length === 0 ? [$this->element] : $paragraphs as $p) {
            $text .= preg_replace("/[\n\r\t ]+/", ' ', HtmlToText::textOf($p)) . ' ';
            if (strlen($text) > 200) {
                break;
            }
        }
        return $text;
    }
}
