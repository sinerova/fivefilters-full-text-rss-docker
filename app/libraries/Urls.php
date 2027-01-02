<?php
declare(strict_types=1);

use Uri\WhatWg\Url;

/** Addresses in pages, resolved as a browser resolves them. */
final class Urls
{
    /** Attributes with an address, by element. */
    private const array ATTRIBUTES = [
        'a' => ['href'], 'img' => ['src'], 'video' => ['src', 'poster'], 'audio' => ['src'], 'source' => ['src'], 'track' => ['src'],
    ];

    /** $url, if it is a string with an http(s) address without control characters, or ''. */
    public static function http(mixed $url): string
    {
        $url = is_string($url) ? trim($url, " \t\r\n\0\x0B") : '';
        return preg_match('/^https?:\/\/[^\x00-\x1f\x7f]+$/iD', $url) === 1 ? $url : '';
    }

    /** $url relative to $base. An http(s) address is left as it is. Null if it cannot be resolved. */
    public static function resolve(string $base, string $url): ?string
    {
        return self::isHttp($url) ? $url : Url::parse($url, self::base($base))?->toAsciiString();
    }

    /** What the addresses in a page are relative to: its first <base href>, or its own address. */
    public static function baseOf(Dom\Document $page, string $url): string
    {
        foreach ($page->getElementsByTagName('base') as $base) {
            if ($base->hasAttribute('href') && $base->parentElement?->localName === 'head') {
                $href = (string)$base->getAttribute('href');
                return ($href === '' ? null : self::resolve($url, $href)) ?? $url;
            }
        }
        return $url;
    }

    /** Makes the addresses in $root and below it absolute. */
    public static function makeAbsolute(Dom\Element $root, string $base): void
    {
        $base = self::base($base);
        if ($base === null) {
            return;
        }
        foreach ([$root, ...$root->querySelectorAll(implode(', ', array_keys(self::ATTRIBUTES)))] as $element) {
            foreach (self::ATTRIBUTES[$element->localName] ?? [] as $attribute) {
                self::makeAttributeAbsolute($element, $attribute, $base);
            }
            if (in_array($element->localName, ['img', 'source'], true) && $element->hasAttribute('srcset')) {
                self::makeSrcsetAbsolute($element, $base);
            }
        }
    }

    private static function makeAttributeAbsolute(Dom\Element $element, string $attribute, Url $base): void
    {
        // Some sites have white space around the address.
        $url = trim(str_replace('%20', ' ', (string)$element->getAttribute($attribute)));
        // An empty src is no image or media, rather than the page itself.
        if (!$element->hasAttribute($attribute) || ($url === '' && $attribute !== 'href')) {
            return;
        }
        $url = str_replace(' ', '%20', $url);
        $absolute = self::isHttp($url) ? null : Url::parse($url, $base);
        if ($absolute !== null) {
            $element->setAttribute($attribute, $absolute->toAsciiString());
        }
    }

    private static function makeSrcsetAbsolute(Dom\Element $element, Url $base): void
    {
        $srcset = Srcset::absolutize((string)$element->getAttribute('srcset'), $base);
        if ($srcset !== '') {
            $element->setAttribute('srcset', $srcset);
            return;
        }
        $element->removeAttribute('srcset');
        $element->removeAttribute('sizes');
    }

    /** $url without Google Analytics' utm_* parameters. */
    public static function withoutTracking(string $url): string
    {
        if (preg_match('/^([^?#]*)\?([^#]*)(.*)$/s', $url, $m) !== 1) {
            return $url;
        }
        $query = implode('&', array_filter(explode('&', $m[2]), static fn(string $parameter) => preg_match('/^(utm_[a-z]+=|$)/i', $parameter) !== 1));
        return $m[1] . ($query === '' ? '' : "?$query") . $m[3];
    }

    private static function isHttp(string $url): bool
    {
        return preg_match('!^https?://!i', $url) === 1;
    }

    /** Some sites have a // in the path of a base address, which keeps addresses from resolving properly. */
    private static function base(string $url): ?Url
    {
        $base = Url::parse($url);
        return $base?->withPath((string)preg_replace('!//+!', '/', $base->getPath()));
    }
}
