<?php
declare(strict_types=1);

/** What was found in a page. Null or empty: not found. */
final class Article
{
    public ?string $title = null;
    /** The content, in the document of $readability. Without one, the page is no article that we can read. */
    public ?Dom\Element $body = null;
    /** @var list<string> */
    public array $authors = [];
    /** A UNIX timestamp. */
    public ?int $date = null;
    public ?string $language = null;
    /** @var array<string, string> Open Graph and Twitter Card properties, by name */
    public array $card = [];
    public bool $isNativeAd = false;
    /** The link to the next page, as it is in the page. */
    public ?string $nextPage = null;

    /** @param string $part as in site rules: title, body, author or date */
    public function lacks(string $part): bool
    {
        return match ($part) {
            'title' => $this->title === null,
            'body' => $this->body === null,
            'author' => $this->authors === [],
            default => $this->date === null,
        };
    }

    /** @param string $base what the addresses in the page are relative to */
    public function __construct(public readonly Readability $readability, public readonly string $base)
    {
    }
}
