<?php
declare(strict_types=1);

/** Evaluates the XPath expressions of site rules, which can be invalid, on a page. */
final readonly class XPaths
{
    private Dom\XPath $xpath;

    public function __construct(Dom\Document $page)
    {
        $this->xpath = new Dom\XPath($page);
    }

    /** @return string|list<Dom\Node> the string or the nodes that $expression gives; no nodes if it is invalid */
    public function find(string $expression): string|array
    {
        try {
            $found = @$this->xpath->evaluate($expression);
        } catch (Error) {
            return [];
        }
        return match (true) {
            is_string($found) => trim($found),
            $found instanceof Dom\NodeList => array_values(iterator_to_array($found)),
            default => [],
        };
    }

    public function matches(string $expression): bool
    {
        $found = $this->find($expression);
        return is_array($found) && $found !== [];
    }

    /**
     * The address that the first matching expression gives: a string, an attribute, or an element's href.
     *
     * @param iterable<string> $expressions
     */
    public function link(iterable $expressions): ?string
    {
        foreach ($expressions as $expression) {
            $found = $this->find($expression);
            $links = is_string($found) ? [$found] : array_map(self::address(...), $found);
            foreach ($links as $link) {
                if ($link !== null && $link !== '') {
                    return $link;
                }
            }
        }
        return null;
    }

    private static function address(Dom\Node $node): ?string
    {
        return $node instanceof Dom\Element ? $node->getAttribute('href') : ($node instanceof Dom\Attr ? $node->value : null);
    }
}
