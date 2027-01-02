<?php

use PHPUnit\Framework\TestCase;

/** The default fingerprints (3.9.12: Substack on custom domains). */
final class FingerprintTest extends TestCase
{
    private static function hostFor(string $html): ?string
    {
        return new SiteConfigs('', '', new Options()->fingerprints)->software($html);
    }

    public function testSubstackPagesOnCustomDomainsGetTheSubstackConfig(): void
    {
        $head = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"/>'
            . '<link rel="preconnect" href="https://substackcdn.com" />'
            . '<title>Some Newsletter</title></head><body></body></html>';
        $this->assertSame('fingerprint.substack.com', self::hostFor($head));
    }

    public function testOrdinaryPagesAndNearMissesDoNotMatchSubstack(): void
    {
        $this->assertNull(self::hostFor('<html><head><title>x</title></head><body>a plain page</body></html>'));
        // mentioning substackcdn.com in the body, or preconnecting to another host, is not a Substack page
        $this->assertNull(self::hostFor('<html><head></head><body>' . str_repeat('x', 9000) . '<link rel="preconnect" href="https://substackcdn.com" /></body></html>'));
        $this->assertNull(self::hostFor('<html><head><link rel="preconnect" href="https://cdn.example.com" /></head></html>'));
    }

    public function testExistingFingerprintsStillMatch(): void
    {
        $this->assertSame('fingerprint.wordpress.com', self::hostFor('<html><head><meta name="generator" content="WordPress 6.5" /></head></html>'));
        $this->assertSame('fingerprint.blogspot.com', self::hostFor('<html><head><meta name="generator" content="Blogger"></head></html>'));
    }
}
