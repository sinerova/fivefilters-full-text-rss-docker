<?php
/**
 * srcset handling for extracted content.
 *
 * Since 3.9.5 relative URLs in srcset are rewritten to absolute form, in line with img src
 * (3.8 removed srcset when it only held relative URLs).
 */
final class Srcset {
	const MAX_LENGTH = 16384;
	const MAX_CANDIDATES = 50;

	/**
	 * Split a srcset value into array(array(url, descriptor), ...). Follows the HTML parsing rules in outline:
	 * a candidate URL is a run of non-whitespace (it may contain commas), trailing commas end the candidate,
	 * and the descriptor runs to the next comma outside parentheses.
	 */
	public static function parse($srcset) {
		$srcset = (string)$srcset;
		$out = array();
		$len = strlen($srcset);
		$i = 0;
		while ($i < $len && count($out) < self::MAX_CANDIDATES) {
			while ($i < $len && ($srcset[$i] === ',' || ctype_space($srcset[$i]))) $i++;
			if ($i >= $len) break;
			$start = $i;
			while ($i < $len && !ctype_space($srcset[$i])) $i++;
			$url = substr($srcset, $start, $i - $start);
			$desc = '';
			if (substr($url, -1) === ',') {
				$url = rtrim($url, ',');
			} else {
				$dstart = $i;
				$depth = 0;
				while ($i < $len) {
					$ch = $srcset[$i];
					if ($ch === '(') $depth++;
					elseif ($ch === ')' && $depth > 0) $depth--;
					elseif ($ch === ',' && $depth === 0) break;
					$i++;
				}
				$desc = trim(substr($srcset, $dstart, $i - $dstart));
			}
			if ($url !== '') $out[] = array($url, $desc);
		}
		return $out;
	}

	/**
	 * Return $srcset with every URL made absolute against $base (a string or Uri\WhatWg\Url).
	 * Candidates that are not http(s) after resolution, or whose descriptor is not "<n>w" or "<n>x",
	 * are dropped. Returns '' if nothing usable is left or the value is oversized.
	 */
	public static function absolutize($srcset, $base) {
		return self::filter($srcset, $base);
	}

	/**
	 * Like absolutize(), but without a base: relative URLs are dropped too. Used by the XSS filter so that
	 * fallback descriptions (and HTML when rewrite_relative_urls is disabled) cannot emit javascript:, data:
	 * or file:// candidates inside srcset attributes.
	 */
	public static function sanitize($srcset) {
		return self::filter($srcset, null);
	}

	/** Resolves relative URLs against $base unless it is null, then keeps the valid http(s) candidates. */
	private static function filter($srcset, $base) {
		$srcset = (string)$srcset;
		if ($srcset === '' || strlen($srcset) > self::MAX_LENGTH) return '';
		// an invalid base resolves nothing, so relative URLs are dropped as without one
		if (is_string($base)) $base = Uri\WhatWg\Url::parse($base);
		$kept = array();
		foreach (self::parse($srcset) as list($url, $desc)) {
			if (!preg_match('!^https?://!i', $url)) {
				$absolute = ($base === null) ? null : Uri\WhatWg\Url::parse($url, $base);
				$url = ($absolute === null) ? '' : $absolute->toAsciiString();
			}
			if (!preg_match('!^https?://\S+$!i', $url) || substr($url, -1) === ',') continue;
			if ($desc !== '' && !preg_match('/^\d+(\.\d+)?[wx]$/i', $desc)) continue;
			$kept[] = ($desc === '') ? $url : $url.' '.$desc;
		}
		return implode(', ', $kept);
	}
}
