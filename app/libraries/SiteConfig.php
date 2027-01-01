<?php
declare(strict_types=1);

/**
 * The rules for a site: what a file in site_config/ says, or several merged.
 *
 * @author Keyvan Minoukadeh
 * @copyright 2017 Keyvan Minoukadeh
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPL v3
 */
final class SiteConfig
{
    /**
     * Directives that can be repeated. Most are XPath expressions, tried in order (title, body, author, date, the links,
     * native_ad_clue) or all applied (strip). strip_id_or_class and strip_image_src are pieces of attributes. Each
     * find_string is replaced in the HTML by the replace_string with the same number.
     */
    private const array LISTS = [
        'title', 'body', 'author', 'date', 'strip', 'strip_id_or_class', 'strip_image_src', 'native_ad_clue',
        'single_page_link', 'single_page_link_in_feed', 'next_page_link', 'find_string', 'replace_string',
    ];
    /**
     * Directives that are "yes" or "no", and what they are without one: clean up the body (prune), detect what the rules
     * do not find and use the next rules too (autodetect_on_failure), put the og:image before an article without
     * images (insert_detected_image), do not use JSON-LD (skip_json_ld).
     */
    private const array FLAGS = ['prune' => true, 'autodetect_on_failure' => true, 'insert_detected_image' => true, 'skip_json_ld' => false];

    /** @var array<string, list<string>> by directive */
    private array $lists = [];
    /** @var array<string, bool> by directive */
    private array $flags = [];
    /** @var array<string, string> HTTP headers to send, by lower-case name */
    public private(set) array $headers = [];
    /** @var array<string, string> if_page_contains: the condition (XPath) of a single_page_link, by the link's expression */
    public private(set) array $conditions = [];

    /** @return list<string> */
    public function all(string $directive): array
    {
        return $this->lists[$directive] ?? [];
    }

    public function is(string $flag): bool
    {
        return $this->flags[$flag] ?? self::FLAGS[$flag];
    }

    /** The HTML with the site's replacements made. */
    public function replaceStrings(string $html): string
    {
        $find = $this->all('find_string');
        $replace = $this->all('replace_string');
        if (count($find) !== count($replace)) {
            Debug::log('Skipped string replacement - incorrect number of find-replace strings in site config');
            return $html;
        }
        return str_replace($find, $replace, $html);
    }

    /** These rules, then those of $other. Where there can be only one, this one's counts. */
    public function mergedWith(self $other): self
    {
        $merged = clone $this;
        foreach ($other->lists as $directive => $values) {
            $values = array_merge($this->all($directive), $values);
            $paired = $directive === 'find_string' || $directive === 'replace_string';
            $merged->lists[$directive] = $paired ? $values : array_values(array_unique($values));
        }
        $merged->flags += $other->flags;
        $merged->headers += $other->headers;
        $merged->conditions += $other->conditions;
        return $merged;
    }

    public static function parse(string $text): self
    {
        $config = new self();
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if (preg_match('!^(replace_string|http_header)\((.*?)\)\s*:(.*)$!', $line, $m) === 1) {
                $config->addNamed($m[1], $m[2], trim($m[3]));
            } elseif (str_contains($line, ':') && $line[0] !== '#') {
                [$directive, $value] = explode(':', $line, 2);
                $config->add(trim($directive), trim($value));
            }
        }
        return $config;
    }

    private function add(string $directive, string $value): void
    {
        $directive = $directive === 'strip_attr' ? 'strip' : $directive; // strip: //img/@srcset removes attributes, too
        if (in_array($directive, self::LISTS, true)) {
            $this->lists[$directive][] = $value;
        } elseif (isset(self::FLAGS[$directive])) {
            $this->flags[$directive] = $value === 'yes';
        } elseif ($directive === 'if_page_contains' && $this->all('single_page_link') !== []) {
            $this->conditions[array_last($this->all('single_page_link'))] = $value;
        }
    }

    /** replace_string(find): replace, or http_header(name): value */
    private function addNamed(string $directive, string $name, string $value): void
    {
        if ($directive === 'http_header') {
            $this->headers[strtolower(trim($name))] = $value;
            return;
        }
        $this->lists['find_string'][] = $name;
        $this->lists['replace_string'][] = $value;
    }
}
