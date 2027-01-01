<?php
declare(strict_types=1);

/** The site rules in two folders: the user's own (custom) and the bundled ones (standard). */
final class SiteConfigs
{
    private const string HOST = '/^(([a-zA-Z0-9-]*[a-zA-Z0-9])\.)*([A-Za-z0-9-]*[A-Za-z0-9])$/';

    /** @var array<string, ?SiteConfig> by file */
    private array $files = [];

    /** @param array<string, string|array{hostname: string, head?: bool}> $fingerprints see Options::$fingerprints */
    public function __construct(private readonly string $custom, private readonly string $standard, private readonly array $fingerprints = [])
    {
    }

    /**
     * The rules for a page, merged in this order until one says "autodetect_on_failure: no": those for its host, for the
     * software it is made with (by a fingerprint in $html) and for every site (global.txt).
     */
    public function forPage(string $url, string $html = ''): SiteConfig
    {
        $config = $this->forHost((string)parse_url($url, PHP_URL_HOST)) ?? new SiteConfig();
        $software = $this->software($html);
        if ($software !== null) {
            $config = self::merge($config, fn() => $this->forHost($software));
        }
        return self::merge($config, fn() => $this->inBoth(['global']));
    }

    /** The host whose rules to use for the software that made the page, or null. */
    public function software(string $html): ?string
    {
        $head = substr($html, 0, 8000);
        foreach ($this->fingerprints as $fingerprint => $rule) {
            $rule = is_string($rule) ? ['hostname' => $rule] : $rule;
            if (str_contains($rule['head'] ?? false ? $head : $html, $fingerprint)) {
                Debug::log("Found fingerprint: {$rule['hostname']}");
                return $rule['hostname'];
            }
        }
        return null;
    }

    /** The rules in <host>.txt, or else in .<parent>.txt, which is for all subdomains. */
    private function forHost(string $host): ?SiteConfig
    {
        $host = (string)preg_replace('/^(?:www)?\./', '', strtolower(rtrim($host, '.')));
        if (strlen($host) > 200 || preg_match(self::HOST, $host) !== 1) {
            return null;
        }
        $dot = strpos($host, '.');
        return $this->inBoth($dot === false ? [$host] : [$host, substr($host, $dot)]);
    }

    /**
     * The rules in the first of the files $names in custom/, then those in standard/.
     *
     * @param non-empty-list<string> $names
     */
    private function inBoth(array $names): ?SiteConfig
    {
        $custom = $this->first($this->custom, $names);
        return $custom === null ? $this->first($this->standard, $names) : self::merge($custom, fn() => $this->first($this->standard, $names));
    }

    /** @param Closure(): ?SiteConfig $next */
    private static function merge(SiteConfig $config, Closure $next): SiteConfig
    {
        $other = $config->is('autodetect_on_failure') ? $next() : null;
        return $other === null ? $config : $config->mergedWith($other);
    }

    /** @param non-empty-list<string> $names */
    private function first(string $folder, array $names): ?SiteConfig
    {
        foreach ($names as $name) {
            $file = "$folder/$name.txt";
            if (!array_key_exists($file, $this->files)) {
                $text = is_file($file) ? (string)file_get_contents($file) : '';
                $this->files[$file] = $text === '' ? null : SiteConfig::parse($text);
                Debug::log($text === '' ? "No site rules in $file" : "Site rules in $file");
            }
            if ($this->files[$file] !== null) {
                return $this->files[$file];
            }
        }
        return null;
    }
}
