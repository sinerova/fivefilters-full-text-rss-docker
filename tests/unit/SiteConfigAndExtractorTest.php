<?php

use PHPUnit\Framework\TestCase;

require_once FTR_APP_DIR . '/libraries/content-extractor/SiteConfig.php';
require_once FTR_APP_DIR . '/libraries/content-extractor/ContentExtractor.php';
require_once FTR_APP_DIR . '/libraries/readability/Readability.php';
require_once FTR_APP_DIR . '/libraries/feedwriter/FeedWriter.php';

/**
 * Regression tests for SiteConfig caching, ContentExtractor edge cases, and FeedWriter JSON encoding.
 */
final class SiteConfigAndExtractorTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/ftrsce-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/custom', 0777, true);
        mkdir($this->tmpDir . '/standard', 0777, true);
        // Reset SiteConfig's static cache so tests are isolated.
        $prop = new ReflectionProperty(SiteConfig::class, 'config_cache');
        $prop->setValue(null, array());
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tmpDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $e) {
                $e->isDir() ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
            }
            @rmdir($this->tmpDir);
        }
        $prop = new ReflectionProperty(SiteConfig::class, 'config_cache');
        $prop->setValue(null, array());
    }

    public function testCustomAndStandardSiteConfigsMergeWithoutCacheKeyCollision(): void
    {
        file_put_contents($this->tmpDir . '/custom/merge.example.txt', "title: //h1\nfind_string: A\nreplace_string: B\n");
        file_put_contents($this->tmpDir . '/standard/merge.example.txt', "body: //article\nauthor: //span[@class='by']\n");

        SiteConfig::set_config_path($this->tmpDir . '/custom', $this->tmpDir . '/standard');
        $config = SiteConfig::build('merge.example');

        $this->assertInstanceOf(SiteConfig::class, $config);
        $this->assertSame(array('//h1'), $config->title, 'custom rules kept');
        $this->assertSame(array('//article'), $config->body, 'standard fallback rules must be merged');
        $this->assertSame(array("//span[@class='by']"), $config->author, 'standard author rules must be merged');
        $this->assertSame(array('A'), $config->find_string, 'custom find_string must not be duplicated onto itself');
        $this->assertSame(array('B'), $config->replace_string);
    }

    public function testTextOnlyBodyDoesNotEmitNullPropertyWarnings(): void
    {
        $extractor = new ContentExtractor($this->tmpDir . '/custom', $this->tmpDir . '/standard');
        $extractor->defaultParser = 'libxml';
        $extractor->setUserSubmittedConfig("title: //title\nbody: //div[@id='b']\n");
        $ok = $extractor->process(
            '<html><head><title>Plain Title</title></head><body><div id="b">plain text only</div></body></html>',
            'http://textonly.example/'
        );
        $this->assertTrue($ok);
        $this->assertSame('Plain Title', $extractor->getTitle());
        $this->assertStringContainsString('plain text only', $extractor->getContent()->textContent);
    }

    public function testLazyLoadNoscriptFallbackDoesNotDropImageWhenNoscriptIsEmpty(): void
    {
        $extractor = new ContentExtractor($this->tmpDir . '/custom', $this->tmpDir . '/standard');
        $extractor->defaultParser = 'html5php';
        $extractor->setUserSubmittedConfig("title: //h1\nbody: //article\nprune: no\n");
        // An empty or unparseable <noscript> sibling previously caused both <noscript> and <img> to be deleted.
        $html = '<!DOCTYPE html><html><body><article><h1>Lazy</h1>'
            . '<p>Body paragraph with lazy image.</p>'
            . '<img src="1x1.gif" data-lazy-src="http://cdn.example/real.jpg"><noscript></noscript>'
            . '</article></body></html>';
        $this->assertTrue($extractor->process($html, 'http://lazy.example/'));
        $imgs = $extractor->getContent()->getElementsByTagName('img');
        $this->assertSame(1, $imgs->length, 'image must not be silently dropped when noscript produces no nodes');
        $this->assertSame('http://cdn.example/real.jpg', $imgs->item(0)->getAttribute('src'));
    }

    public function testUserSubmittedConfigIsNotMutatedAcrossItems(): void
    {
        file_put_contents($this->tmpDir . '/standard/site-one.example.txt', "strip: //div[@class='ads']\n");
        $extractor = new ContentExtractor($this->tmpDir . '/custom', $this->tmpDir . '/standard');
        $extractor->defaultParser = 'libxml';
        $extractor->setUserSubmittedConfig("body: //article\nprune: no\n");

        $extractor->process('<html><body><article><p>One</p><div class="ads">ad</div></article></body></html>', 'http://site-one.example/a');
        $extractor->process('<html><body><article><p>Two</p><div class="ads">keep-me</div></article></body></html>', 'http://site-two.example/b');

        $this->assertStringContainsString('keep-me', $extractor->getContent()->textContent, 'site-one rules must not leak into site-two via mutated userSubmittedConfig');
    }

    public function testStripImagesRemovesBareImageBody(): void
    {
        $extractor = new ContentExtractor($this->tmpDir . '/custom', $this->tmpDir . '/standard');
        $extractor->defaultParser = 'libxml';
        $extractor->stripImages = true;
        $extractor->setUserSubmittedConfig("title: //title\nbody: //img[@id='hero']\nprune: no\n");

        $this->assertTrue($extractor->process('<html><head><title>Pic</title></head><body><img id="hero" src="http://example.com/a.jpg"></body></html>', 'http://pic.example/'));
        $this->assertNotSame('img', strtolower($extractor->getContent()->tagName));
        $this->assertSame(0, $extractor->getContent()->getElementsByTagName('img')->length);
    }

    public function testFeedWriterJsonSubstitutesInvalidUtf8InsteadOfEmptyOutput(): void
    {
        $fw = new FeedWriter(JSON);
        $fw->setTitle("Bad \xFF UTF-8");
        $fw->setLink('http://example.com/');
        $item = $fw->createNewItem();
        $item->setTitle("Item \xC3\x28 Title");
        $item->setDescription("Desc \x80 text");
        $fw->addItem($item);

        ob_start();
        @$fw->generateFeed();
        $out = (string)ob_get_clean();

        $this->assertNotSame('', $out, 'invalid UTF-8 must not produce an empty JSON response');
        $decoded = json_decode($out, true);
        $this->assertIsArray($decoded);
        $this->assertStringContainsString('Bad', $decoded['rss']['channel']['title']);
    }
}
