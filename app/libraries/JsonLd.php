<?php
declare(strict_types=1);

/**
 * Title, author and date from schema.org Article data in JSON-LD <script> elements.
 *
 * Pure function over script contents (no DOM, no I/O) so it can be tested directly and holds no
 * state between calls: nothing can leak from one fetched item into the next.
 *
 * Page content is untrusted. Everything is bounded (script count, bytes, JSON depth, entities) and
 * only plain scalar strings are used; values are reduced to text (tags removed, entities decoded,
 * whitespace collapsed). Callers still escape for their output format.
 */
final class JsonLd
{
    public const int MAX_SCRIPTS = 10;
    public const int MAX_BYTES = 524288;
    public const int MAX_DEPTH = 16;
    public const int MAX_ENTITIES = 500;
    public const int MAX_AUTHORS = 10;
    public const int MAX_TITLE = 500;
    public const int MAX_NAME = 200;

    /**
     * @param list<string> $scripts contents of <script type="application/ld+json"> elements
     * @return array{title: ?string, authors: list<string>, date: ?int}
     */
    public static function extract(array $scripts): array
    {
        $entities = [];
        foreach (array_slice($scripts, 0, self::MAX_SCRIPTS) as $script) {
            self::collect(self::decode($script), $entities, 0);
        }
        // Use the data only if the page describes exactly one article. A page with several (a listing,
        // say) says nothing reliable about the one article we are extracting.
        $articles = [];
        foreach (array_filter($entities, self::isArticle(...)) as $entity) {
            $articles[serialize($entity)] = $entity;
        }
        if (count($articles) !== 1) {
            return ['title' => null, 'authors' => [], 'date' => null];
        }
        $article = reset($articles);
        return [
            'title' => self::text($article['headline'] ?? null, self::MAX_TITLE) ?? self::text($article['name'] ?? null, self::MAX_TITLE),
            'authors' => self::names($article['author'] ?? null, $entities, 0),
            'date' => self::time($article['datePublished'] ?? null) ?? self::time($article['dateCreated'] ?? null),
        ];
    }

    /** @return array<mixed> empty if it is not JSON that we can use */
    private static function decode(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            return [];
        }
        // Some sites wrap the JSON in a CDATA section, with or without // comment markers.
        $json = preg_replace(['~^(?://\s*)?<!\[CDATA\[~', '~(?://\s*)?\]\]>$~D'], '', trim($json));
        $data = json_decode(trim((string)$json, "\xEF\xBB\xBF \t\r\n"), true, self::MAX_DEPTH, JSON_INVALID_UTF8_SUBSTITUTE);
        return is_array($data) ? $data : [];
    }

    /**
     * Flattens top-level lists and @graph into a list of entities.
     *
     * @param array<mixed> $node
     * @param list<array<mixed>> $entities
     */
    private static function collect(array $node, array &$entities, int $depth): void
    {
        if ($depth > 4 || count($entities) >= self::MAX_ENTITIES) {
            return;
        }
        $isList = array_is_list($node);
        if (!$isList) {
            $entities[] = $node;
        }
        $parts = $isList ? $node : [$node['@graph'] ?? null];
        foreach (array_filter($parts, is_array(...)) as $part) {
            self::collect($part, $entities, $depth + 1);
        }
    }

    /** @param array<mixed> $entity */
    private static function isArticle(array $entity): bool
    {
        // "https://schema.org/NewsArticle" and "schema:NewsArticle" are both "NewsArticle"
        return array_any((array)($entity['@type'] ?? []), static fn(mixed $type) => is_string($type)
            && preg_match('~^(?:.*[/:#])?(?:\w*Article|BlogPosting|SocialMediaPosting|LiveBlogPosting|Report)$~', $type) === 1);
    }

    /**
     * A name, a Person or Organization with a name, an @id reference to one, or a list of those.
     *
     * @param list<array<mixed>> $entities
     * @return list<string>
     */
    private static function names(mixed $value, array $entities, int $depth): array
    {
        if (!is_array($value) || $depth > 3) {
            $name = $depth > 3 ? null : self::text($value, self::MAX_NAME);
            return $name === null ? [] : [$name];
        }
        if (array_is_list($value)) {
            $names = array_merge(...array_map(static fn(mixed $item) => self::names($item, $entities, $depth + 1), array_slice($value, 0, self::MAX_AUTHORS * 2)));
            return array_slice(array_values(array_unique($names)), 0, self::MAX_AUTHORS);
        }
        $named = isset($value['name']) ? $value : array_find($entities, static fn(array $entity) => isset($entity['@id'], $value['@id']) && $entity['@id'] === $value['@id']);
        $name = $named['name'] ?? null;
        return is_array($name) ? [] : self::names($name, $entities, $depth + 1);
    }

    private static function time(mixed $value): ?int
    {
        $time = is_string($value) && strlen($value) <= 64 ? strtotime(trim($value, "; \t\n\r")) : false;
        return $time === false || $time <= 0 ? null : $time;
    }

    /** Plain text from a string, or null (arrays, numbers and empty results are rejected). */
    private static function text(mixed $value, int $max): ?string
    {
        // Tags are removed before and after decoding: markup that arrives entity-encoded (&lt;img ...&gt;)
        // would otherwise come out as real markup. These fields are plain text by definition.
        $text = is_string($value) ? HtmlSanitizer::stripTags(html_entity_decode(HtmlSanitizer::stripTags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        $text = trim((string)preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text));
        return $text === '' ? null : mb_substr($text, 0, $max, 'UTF-8');
    }
}
