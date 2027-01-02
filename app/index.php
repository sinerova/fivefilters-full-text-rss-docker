<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
// To change this page, put your own next to it as custom_index.php. It gets $options, and can be a changed copy of this file.
$options = Options::load();
if (!defined('_FF_FTR_INDEX')) {
    define('_FF_FTR_INDEX', true);
    if (is_file(__DIR__ . '/custom_index.php')) {
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
        require __DIR__ . '/custom_index.php';
        exit;
    }
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}
$source = 'https://github.com/sinerova/fivefilters-full-text-rss-docker';
$limit = $options->max_entries . ($options->api_keys === [] ? '' : ", or $options->max_entries_with_key with a key");
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, follow">
<title>Full-Text RSS Feeds</title>
<link rel="stylesheet" href="css/index.css">
</head>
<body>
<main>
<h1>
<svg aria-hidden="true" width="32" height="32" viewBox="0 0 32 32">
<circle cx="5" cy="27" r="4" fill="currentColor"/>
<path d="M2 15a15 15 0 0 1 15 15M2 3a27 27 0 0 1 27 27" stroke="currentColor" stroke-width="5" fill="none"/>
</svg>
Full-Text RSS <small><?= _FF_FTR_VERSION ?> · modified version</small>
</h1>

<form action="makefulltextfeed.php" method="get">
<label for="url">Feed or web page address</label>
<div class="entry">
<input id="url" name="url" required autofocus placeholder="example.org/feed.xml">
<?php if ($options->api_keys !== []) { ?>
<label for="key">Access key</label>
<input id="key" name="key"<?= $options->key_required ? ' required' : '' ?>>
<?php } ?>
<button>Create feed <svg aria-hidden="true" width="20" height="20" viewBox="0 0 20 20"><path d="M2 10h15m-7-7 7 7-7 7" fill="none" stroke="currentColor" stroke-width="2"/></svg></button>
</div>
<details>
<summary>Feed options</summary>
<div class="fields">
<label for="max">Items (up to <?= $limit ?>)</label>
<input id="max" name="max" type="number" min="1" value="<?= $options->entries($options->key_required)[0] ?>">
<label for="links">Article links</label>
<select id="links" name="links">
<option value="preserve">Keep</option>
<option value="footnotes">List as footnotes</option>
<option value="remove">Remove</option>
</select>
</div>
<?php if ($options->exclude_items_on_fail === 'user') { ?>
<label><input type="checkbox" name="exc" value="1"> Skip items when text extraction fails</label>
<?php } ?>
<?php if ($options->summary === 'user') { ?>
<label><input type="checkbox" name="summary" value="1"> Add an excerpt</label>
<?php } ?>
<label><input type="checkbox" name="format" value="json"> Use JSON instead of RSS</label>
<?php if ($options->debug === true || $options->debug === 'user') { ?>
<label><input type="checkbox" name="debug" value="1"> Show each step (debug)</label>
<?php } ?>
</details>
</form>

<section>
<h2>Subscribe</h2>
<p>Copy the new feed’s address, then subscribe to it in your feed reader.</p>
<h2>API</h2>
<p><code>extract.php?url=…</code> returns one article as JSON. Use <code>makefulltextfeed.php?url=…</code> for a feed. <a href="<?= $source ?>/blob/master/docs/CONFIGURATION.md#request-parameters">Request parameters</a></p>
<h2>Missing text</h2>
<p>If an article is incomplete, write <a href="<?= $source ?>/blob/master/docs/CONFIGURATION.md#site-rules">site rules</a> to guide extraction.</p>
</section>
</main>
<footer>
<a href="<?= $source ?>">Source code</a>
<details>
<summary>About &amp; licences</summary>
<p>Full-Text RSS is developed by <a href="https://www.fivefilters.org">FiveFilters.org</a>, and licensed under the <a href="license.txt">GNU AGPL v3</a>. This copy is a modified version, and since 2026-11-19 it has been changed and maintained at <a href="<?= $source ?>">github.com/sinerova/fivefilters-full-text-rss-docker</a>, where you can get its source code and report problems. FiveFilters.org does not support it.</p>

<ul>
<li>PHP Readability: <a href="LICENSE-Apache-2.0.txt">Apache License v2</a></li>
<li>SimplePie: <a href="https://opensource.org/license/bsd-3-clause">BSD</a></li>
<li>Humble HTTP Agent: <a href="license.txt">AGPL v3</a></li>
<li>Text_LanguageDetect: <a href="https://opensource.org/license/bsd-3-clause">BSD</a></li>
</ul>
</details>
</footer>
</body>
</html>
