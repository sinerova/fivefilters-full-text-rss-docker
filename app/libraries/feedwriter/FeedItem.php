<?php
declare(strict_types=1);

/**
 * Feed item for Full-Text RSS. Stores elements, then builds an RSS 2.0 item or a JSON object.
 *
 * @phpstan-type Attributes array<string, scalar|null>
 */
final class FeedItem
{
    /** @var array<string, non-empty-list<array{scalar|null, Attributes}>> content and attributes, by element name */
    private array $elements = [];

    /**
     * Sets an element. Replaces earlier values with the same name.
     *
     * @param Attributes $attributes
     */
    public function setElement(string $name, string|int|float|bool|null $content, array $attributes = []): void
    {
        $this->elements[$name] = [[$content, $attributes]];
    }

    /**
     * Adds an element. Repeated names are kept in order (e.g. dc:creator, category).
     *
     * @param Attributes $attributes
     */
    public function addElement(string $name, string|int|float|bool|null $content, array $attributes = []): void
    {
        $this->elements[$name][] = [$content, $attributes];
    }

    public function setDescription(?string $description): void
    {
        $this->setElement('description', $description);
    }

    public function setTitle(?string $title): void
    {
        $this->setElement('title', $title);
    }

    public function setLink(?string $link): void
    {
        $safe = FeedWriter::sanitizeHttpUrl($link);
        if ($safe !== '') {
            $this->setElement('link', $safe);
        } else {
            unset($this->elements['link']);
        }
    }

    /**
     * Sets pubDate from a UNIX timestamp or a date string. Unparseable dates are ignored.
     */
    public function setDate(int|string $date): void
    {
        $time = is_numeric($date) ? (int)$date : strtotime($date);
        if ($time !== false) {
            $this->setElement('pubDate', date(DATE_RSS, $time));
        }
    }

    /**
     * Builds the RSS 2.0 item. The og: and twitter: tags are left out of RSS,
     * as before; they appear only in JSON output.
     */
    public function buildRss(): string
    {
        $xml = "<item>\n";
        if (!isset($this->elements['title']) && !isset($this->elements['description'])) {
            $xml .= FeedWriter::node('description', '');
        }
        foreach ($this->elements as $name => $values) {
            if (preg_match('/^(twitter|og):/i', $name) === 1) {
                continue;
            }
            foreach ($values as [$content, $attributes]) {
                if ($name === 'guid') {
                    $attributes = ['isPermaLink' => ($attributes['isPermaLink'] ?? '') === 'true' ? 'true' : 'false'];
                }
                $xml .= FeedWriter::node($name, $content, $attributes);
            }
        }
        return $xml . "</item>\n";
    }

    /**
     * Builds the item's JSON object. ":" in names becomes "_". Repeated elements become arrays, and
     * an element with attributes only becomes {"@attributes": {...}}.
     *
     * @return array<string, mixed>
     */
    public function buildJson(): array
    {
        $json = [];
        foreach ($this->elements as $name => $values) {
            $nodes = [];
            foreach ($values as [$content, $attributes]) {
                $nodes[] = $attributes !== [] && ($content === '' || $content === null) ? ['@attributes' => $attributes] : $content;
            }
            $json[strtr($name, ':', '_')] = count($nodes) > 1 ? $nodes : $nodes[0];
        }
        return $json;
    }
}
