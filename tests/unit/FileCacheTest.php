<?php

use PHPUnit\Framework\TestCase;

require_once FTR_APP_DIR . '/libraries/FileCache.php';

/**
 * The disk cache of feed output (FileCache, which replaced Zend_Cache): entries, expiry, atomic writes,
 * damaged files, permissions, and clean(), including the files Zend_Cache left in the same directories.
 */
final class FileCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ftr-cache-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $e) {
            ($e->isDir() && !$e->isLink()) ? rmdir($e->getPathname()) : unlink($e->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return string[] the files under the cache directory, relative to it */
    private function files(): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $e) {
            $out[] = substr($e->getPathname(), strlen($this->dir) + 1);
        }
        sort($out);
        return $out;
    }

    private static function id(string $s): string
    {
        return hash('sha256', $s);
    }

    public function testSavedEntryIsLoadedAsItWasSaved(): void
    {
        $cache = new FileCache($this->dir, 60);
        $data = "<rss>\n\0binary\r\nftr1 1 1\n</rss>";
        $this->assertTrue($cache->save($data, self::id('a')));
        $this->assertSame($data, $cache->load(self::id('a')));
        $this->assertFalse($cache->load(self::id('b')));
        $this->assertSame(['ftr-' . self::id('a')], $this->files());
        $this->assertStringStartsWith('ftr1 ', file_get_contents($this->dir . '/ftr-' . self::id('a')));
    }

    public function testLifetimeOfOneEntryAndItsExpiryTime(): void
    {
        $cache = new FileCache($this->dir, 7200);
        $now = time();
        $cache->save('failed', self::id('a'), 300);
        $cache->save('fine', self::id('b'));
        $cache->save('gone', self::id('c'), -10);
        $this->assertSame('failed', $cache->load(self::id('a'), $expires));
        $this->assertEqualsWithDelta($now + 300, $expires, 5);
        $this->assertSame('fine', $cache->load(self::id('b'), $expires));
        $this->assertEqualsWithDelta($now + 7200, $expires, 5);
        $this->assertFalse($cache->load(self::id('c')));
    }

    public function testInvalidIdIsNeitherSavedNorLoaded(): void
    {
        $cache = new FileCache($this->dir, 60);
        foreach (['', '../x', 'a/b', 'a.b', str_repeat('a', 129)] as $id) {
            $this->assertFalse($cache->save('x', $id), $id);
            $this->assertFalse($cache->load($id), $id);
        }
        $this->assertSame([], $this->files());
    }

    public function testExpiredEntryIsAMiss(): void
    {
        (new FileCache($this->dir, -10))->save('old', self::id('a'));
        (new FileCache($this->dir, 60))->save('new', self::id('b'));
        $cache = new FileCache($this->dir, 60);
        $this->assertFalse($cache->load(self::id('a')));
        $this->assertSame('new', $cache->load(self::id('b')));
    }

    public function testSaveReplacesTheEntryAndLeavesNoTemporaryFile(): void
    {
        $cache = new FileCache($this->dir, 60, 2);
        $this->assertTrue($cache->save(str_repeat('a', 100000), self::id('a')));
        $this->assertTrue($cache->save('second', self::id('a')));
        $this->assertSame('second', $cache->load(self::id('a')));
        $hash = hash('crc32b', self::id('a'));
        $this->assertSame(['ftr-' . $hash[0] . '/ftr-' . substr($hash, 0, 2) . '/ftr-' . self::id('a')], $this->files());
    }

    public function testDamagedEntryIsAMiss(): void
    {
        $cache = new FileCache($this->dir, 60);
        $cache->save('complete payload', self::id('truncated'));
        $file = $this->dir . '/ftr-' . self::id('truncated');
        file_put_contents($file, substr(file_get_contents($file), 0, -1));
        $this->assertFalse($cache->load(self::id('truncated')));

        foreach (['no header' => 'payload', 'other format' => "a:1:{i:0;s:1:\"x\";}\npayload", 'long' => sprintf("ftr1 %d 1\nxx", time() + 60), 'empty' => ''] as $name => $content) {
            file_put_contents($this->dir . '/ftr-' . self::id($name), $content);
            $this->assertFalse($cache->load(self::id($name)), $name);
        }
    }

    public function testFilesAre0640AndDirectories0750WhateverTheUmask(): void
    {
        $old = umask(0077);
        try {
            (new FileCache($this->dir . '/rss', 60, 1))->save('x', self::id('a'));
        } finally {
            umask($old);
        }
        $hash = hash('crc32b', self::id('a'));
        clearstatcache();
        $this->assertSame('0750', sprintf('%04o', fileperms($this->dir . '/rss') & 0777));
        $this->assertSame('0750', sprintf('%04o', fileperms($this->dir . '/rss/ftr-' . $hash[0]) & 0777));
        $this->assertSame('0640', sprintf('%04o', fileperms($this->dir . '/rss/ftr-' . $hash[0] . '/ftr-' . self::id('a')) & 0777));
    }

    public function testCleanRemovesExpiredDamagedTemporaryAndZendCacheFilesOnly(): void
    {
        (new FileCache($this->dir, -10, 1))->save('expired', self::id('expired'));
        $cache = new FileCache($this->dir, 60, 1);
        $cache->save('fresh', self::id('fresh'));
        $shard = 'ftr-' . hash('crc32b', self::id('fresh'))[0];
        file_put_contents($this->dir . '/ftr-' . self::id('damaged'), 'garbage');
        // Zend_Cache's entries and metadata, with and without its subdirectories, under both prefixes.
        mkdir($this->dir . '/ff--a');
        file_put_contents($this->dir . '/ff--a/ff---' . self::id('z1'), 'old');
        file_put_contents($this->dir . '/ff--a/ff---internal-metadatas---' . self::id('z1'), 'a:0:{}');
        file_put_contents($this->dir . '/ff---' . self::id('z2'), 'old');
        mkdir($this->dir . '/zend_cache--0');
        file_put_contents($this->dir . '/zend_cache--0/zend_cache---x', 'old');
        // An interrupted write an hour old, and one in progress.
        file_put_contents($this->dir . '/ftr-tmp-old', 'x');
        touch($this->dir . '/ftr-tmp-old', time() - 7200);
        file_put_contents($this->dir . '/ftr-tmp-new', 'x');
        // Not the cache's: the placeholder, other files, and whatever a link points to.
        file_put_contents($this->dir . '/index.php', '<?php');
        file_put_contents($this->dir . '/notes.txt', 'keep');
        mkdir($this->dir . '/elsewhere');
        file_put_contents($this->dir . '/elsewhere/ftr-' . self::id('x'), 'garbage');
        symlink($this->dir . '/elsewhere', $this->dir . '/ftr-0');

        $this->assertSame(7, $cache->clean());
        $this->assertEqualsCanonicalizing([
            'elsewhere/ftr-' . self::id('x'),
            'ftr-tmp-new',
            'index.php',
            'notes.txt',
            $shard . '/ftr-' . self::id('fresh'),
        ], array_values(array_diff($this->files(), ['ftr-0'])));
        $this->assertTrue(is_link($this->dir . '/ftr-0'));
        $this->assertSame('fresh', $cache->load(self::id('fresh')));
        $this->assertSame(0, (new FileCache($this->dir . '/missing', 60))->clean());
    }

    public function testCleanupFactorOfOneCleansOnEverySave(): void
    {
        (new FileCache($this->dir, -10))->save('expired', self::id('expired'));
        (new FileCache($this->dir, 60, 0, 1))->save('fresh', self::id('fresh'));
        $this->assertSame(['ftr-' . self::id('fresh')], $this->files());
    }
}
