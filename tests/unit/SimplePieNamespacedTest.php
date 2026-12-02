<?php

use PHPUnit\Framework\TestCase;

/**
 * The app uses SimplePie's namespaced classes. The deprecated underscore names and SIMPLEPIE_*
 * constants (SimplePie's library/ directory) were removed on 2026-12-02: they cost a file load
 * and about ninety define() calls on every request and nothing used them.
 */
final class SimplePieNamespacedTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once FTR_APP_DIR . '/libraries/simplepie/autoloader.php';
        require_once FTR_APP_DIR . '/libraries/humble-http-agent/HumbleHttpAgent.php';
        require_once FTR_APP_DIR . '/libraries/humble-http-agent/SimplePie_HumbleHttpAgent.php';
        require_once FTR_APP_DIR . '/libraries/DisableSimplePieSanitize.php';
    }

    public function testLegacyAliasTreeIsGone(): void
    {
        $this->assertDirectoryDoesNotExist(FTR_APP_DIR . '/libraries/simplepie/library');
        $this->assertFalse(defined('SIMPLEPIE_VERSION'));
        $this->assertFalse(class_exists('SimplePie_Autoloader', false));
    }

    public function testAppClassesExtendTheNamespacedOnes(): void
    {
        $this->assertTrue(is_subclass_of('SimplePie_HumbleHttpAgent', \SimplePie\File::class));
        $this->assertTrue(is_subclass_of('DisableSimplePieSanitize', \SimplePie\Sanitize::class));
    }

    public function testFeedParsesWithTheNamespacedApi(): void
    {
        $feed = new \SimplePie\SimplePie();
        $feed->set_raw_data('<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><item><title>One</title><link>http://example.com/1</link></item></channel></rss>');
        $feed->enable_cache(false);
        $feed->set_autodiscovery_level(\SimplePie\SimplePie::LOCATOR_NONE);
        $this->assertTrue($feed->init());
        $this->assertSame(1, count($feed->get_items(0, 5)));
        $this->assertNotNull($feed->get_channel_tags(\SimplePie\SimplePie::NAMESPACE_RSS_20, 'title'));
    }

    public function testRelativeUrlsAreMadeAbsolute(): void
    {
        $base = new \SimplePie\IRI('https://example.com/a/b/');
        $this->assertSame('https://example.com/a/c.html', (string)\SimplePie\IRI::absolutize($base, '../c.html'));
    }

    public function testShippedParallelismIsWithinTheCap(): void
    {
        // makefulltextfeed.php clamps max_parallel_requests to 1..20.
        $src = (string)file_get_contents(dirname(FTR_APP_DIR) . '/docker/custom_config.php');
        $this->assertSame(1, preg_match('/^\$options->max_parallel_requests\s*=\s*(\d+);/m', $src, $m));
        $this->assertGreaterThanOrEqual(1, (int)$m[1]);
        $this->assertLessThanOrEqual(20, (int)$m[1]);
    }
}
