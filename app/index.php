<?php
declare(strict_types=1);

header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
// To change this page, put your own next to it as custom_index.php.
if (is_file(__DIR__ . '/custom_index.php')) {
    require __DIR__ . '/custom_index.php';
    exit;
}
require __DIR__ . '/config.php';
$options = Options::load();
$source = 'https://github.com/sinerova/fivefilters-full-text-rss-docker';
$limit = $options->max_entries . ($options->api_keys === [] ? '' : ", or $options->max_entries_with_key with a key");
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, follow">
<title>Full-Text RSS Feeds | from fivefilters.org</title>
<link rel="stylesheet" href="css/index.css">
</head>
<body>
<h1>Full-Text RSS <?= _FF_FTR_VERSION ?> <small>modified version of the software from <a href="https://www.fivefilters.org">FiveFilters.org</a></small></h1>

<form action="makefulltextfeed.php">
<label for="url">Address of a feed or a web page</label>
<input id="url" name="url" required autofocus placeholder="example.org/feed.xml">
<?php if ($options->api_keys !== []) { ?>
<label for="key">Access key</label>
<input id="key" name="key"<?= $options->key_required ? ' required' : '' ?>>
<?php } ?>
<label for="max">Items in the feed (at most <?= $limit ?>)</label>
<input id="max" name="max" type="number" min="1" value="<?= $options->default_entries ?>">
<label for="links">Links in the text</label>
<select id="links" name="links">
<option value="preserve">keep</option>
<option value="footnotes">list as footnotes</option>
<option value="remove">remove</option>
</select>
<?php if ($options->exclude_items_on_fail === 'user') { ?>
<label><input type="checkbox" name="exc" value="1"> Leave out items whose text cannot be extracted</label>
<?php } ?>
<?php if ($options->summary === 'user') { ?>
<label><input type="checkbox" name="summary" value="1"> Add an excerpt</label>
<?php } ?>
<label><input type="checkbox" name="format" value="json"> JSON in place of RSS</label>
<?php if ($options->debug === true || $options->debug === 'user') { ?>
<label><input type="checkbox" name="debug" value="1"> Show each step (debug)</label>
<?php } ?>
<button>Create feed</button>
</form>

<h2>Use it</h2>
<ul>
<li><strong>In a feed reader:</strong> create a feed above, and subscribe to the address of the result.</li>
<li><strong>In a program:</strong> <code>extract.php?url=…</code> gives one article as JSON, and <code>makefulltextfeed.php?url=…</code> a feed. See <a href="<?= $source ?>/blob/master/docs/CONFIGURATION.md#request-parameters">all parameters</a>.</li>
<li><strong>If a site is not extracted well:</strong> write <a href="<?= $source ?>/blob/master/docs/CONFIGURATION.md#site-rules">rules for it</a>.</li>
</ul>

<h2>Free software</h2>
<p>Full-Text RSS is developed by FiveFilters.org, and licensed under the <a href="license.txt">GNU AGPL v3</a>. This copy is a modified version: since 2026-11-19 it has been changed and maintained at <a href="<?= $source ?>">github.com/sinerova/fivefilters-full-text-rss-docker</a>, where you can get its source code and report problems. FiveFilters.org does not support it.</p>
<p>It contains:</p>
<ul>
<li>PHP Readability: <a href="LICENSE-Apache-2.0.txt">Apache License v2</a></li>
<li>SimplePie: <a href="https://opensource.org/license/bsd-3-clause">BSD</a></li>
<li>Humble HTTP Agent: <a href="license.txt">AGPL v3</a></li>
<li>Text_LanguageDetect: <a href="https://opensource.org/license/bsd-3-clause">BSD</a></li>
</ul>
</body>
</html>
