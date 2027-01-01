<?php
declare(strict_types=1);

/**
 * Disk cache for feed output: one file per entry, written atomically. Replaces Zend_Cache (Zend Framework 1).
 *
 * Written for this fork (AGPL-3.0, like the application).
 *
 * An entry is the file "ftr-<id>": a header line, "ftr1 <expiry timestamp> <payload length>", and the payload
 * as it was saved. Nothing read from the cache directory is unserialized. A file is written under a temporary
 * name in its directory and renamed into place, so a reader sees a whole entry or none; one whose header or
 * length does not check out is a miss. With $levels > 0, entries go in that many levels of subdirectories.
 *
 * clean() removes expired and unreadable entries, temporary files left by an interrupted write, and the files
 * Zend_Cache wrote to the same directories in earlier versions (ff--*, zend_cache--*). Nothing else is touched.
 */
final class FileCache
{
	private const PREFIX = 'ftr-';
	private const TEMP = 'ftr-tmp-';

	private string $dir;
	private int $lifetime;
	private int $levels;
	private int $cleanupFactor;

	/**
	 * @param int $lifetime seconds an entry is served
	 * @param int $levels levels of subdirectories (0 to 8)
	 * @param int $cleanupFactor run clean() after about one in this many saves (0: never)
	 */
	public function __construct(string $dir, int $lifetime, int $levels = 0, int $cleanupFactor = 0)
	{
		$this->dir = rtrim($dir, '/');
		$this->lifetime = $lifetime;
		$this->levels = max(0, min(8, $levels));
		$this->cleanupFactor = max(0, $cleanupFactor);
	}

	/**
	 * @param int|null $expires set to the entry's expiry timestamp
	 * @return string|false the entry saved for $id, or false if there is none, it expired or it is damaged
	 */
	public function load(string $id, ?int &$expires = null)
	{
		$file = $this->path($id);
		if ($file === null || !is_file($file)) return false;
		$fh = @fopen($file, 'rb');
		if ($fh === false) return false;
		$header = self::header(fgets($fh, 64));
		$data = ($header !== null && $header[0] >= time()) ? stream_get_contents($fh) : false;
		fclose($fh);
		if ($data === false || strlen($data) !== $header[1]) return false;
		$expires = $header[0];
		return $data;
	}

	/** @param int|null $lifetime seconds this entry is served, if not the lifetime given to the constructor */
	public function save(string $data, string $id, ?int $lifetime = null): bool
	{
		$file = $this->path($id, true);
		if ($file === null) return false;
		$tmp = dirname($file) . '/' . self::TEMP . bin2hex(random_bytes(8));
		$fh = @fopen($tmp, 'xb');
		if ($fh === false) return false;
		$ok = fwrite($fh, sprintf("ftr1 %d %d\n", time() + ($lifetime ?? $this->lifetime), strlen($data))) !== false
			&& fwrite($fh, $data) === strlen($data);
		$ok = fclose($fh) && $ok && chmod($tmp, 0640) && @rename($tmp, $file);
		if (!$ok) {
			@unlink($tmp);
			return false;
		}
		if ($this->cleanupFactor > 0 && random_int(1, $this->cleanupFactor) === 1) $this->clean();
		return true;
	}

	/** @return int the number of files removed */
	public function clean(): int
	{
		return is_dir($this->dir) ? $this->sweep($this->dir, time(), 0) : 0;
	}

	private function sweep(string $dir, int $now, int $depth): int
	{
		$removed = 0;
		foreach ((array)@scandir($dir) as $name) {
			$name = (string)$name;
			$path = "$dir/$name";
			if (in_array($name, array('', '.', '..'), true) || is_link($path)) continue;
			if (is_dir($path)) {
				// Subdirectories of this class (ftr-1a) and of Zend_Cache (ff--1a, zend_cache--1a); Zend_Cache's go when empty.
				if ($depth < 8 && preg_match('~^(ftr-|ff--|zend_cache--)[0-9a-f]+\z~', $name, $m) === 1) {
					$removed += $this->sweep($path, $now, $depth + 1);
					if ($m[1] !== self::PREFIX && @scandir($path) === array('.', '..')) @rmdir($path);
				}
				continue;
			}
			if (preg_match('~^(ff|zend_cache)---~', $name) === 1) {
				$stale = true; // a Zend_Cache entry or its metadata
			} elseif (str_starts_with($name, self::TEMP)) {
				$stale = @filemtime($path) < $now - 3600;
			} elseif (str_starts_with($name, self::PREFIX)) {
				$fh = @fopen($path, 'rb');
				$header = ($fh === false) ? null : self::header(fgets($fh, 64));
				if ($fh !== false) fclose($fh);
				$stale = ($header === null || $header[0] < $now);
			} else {
				continue; // index.php, and anything else this class did not write
			}
			if ($stale && @unlink($path)) $removed++;
		}
		return $removed;
	}

	/** The file of entry $id (null if $id is not a valid id), and with $create its directories. */
	private function path(string $id, bool $create = false): ?string
	{
		if (preg_match('~^[A-Za-z0-9_]{1,128}\z~', $id) !== 1) return null;
		$dir = $this->dir;
		$hash = hash('crc32b', $id);
		for ($i = 0; $i <= $this->levels; $i++) {
			if ($create && !is_dir($dir)) {
				if (@mkdir($dir, 0750, $i === 0)) chmod($dir, 0750);
				if (!is_dir($dir)) return null;
			}
			if ($i < $this->levels) $dir .= '/' . self::PREFIX . substr($hash, 0, $i + 1);
		}
		return $dir . '/' . self::PREFIX . $id;
	}

	/** @return array{int, int}|null the expiry time and payload length in a header line, or null if it is not one */
	private static function header(string|false $line): ?array
	{
		return (is_string($line) && preg_match('~^ftr1 (\d{1,19}) (\d{1,19})\n\z~', $line, $m) === 1) ? array((int)$m[1], (int)$m[2]) : null;
	}
}
