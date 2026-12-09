<?php
// Full-Text RSS: Create Full-Text Feeds
// Author: Keyvan Minoukadeh
// Copyright (c) 2017 Keyvan Minoukadeh
// License: AGPLv3
// Version: 3.8
// Date: 2017-09-25
// More info: http://fivefilters.org/content-only/
// Help: http://help.fivefilters.org

/*
This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU Affero General Public License for more details.

You should have received a copy of the GNU Affero General Public License
along with this program.  If not, see <http://www.gnu.org/licenses/>.
*/

// Usage
// -----
// Request this file passing it a web page or feed URL in the querystring: makefulltextfeed.php?url=example.org/article
// For more request parameters, see http://help.fivefilters.org/customer/portal/articles/226660-usage

libxml_use_internal_errors(true);
// External entity loading is disabled by default since PHP 8.0 (function deprecated).
if (PHP_VERSION_ID < 80000) libxml_disable_entity_loader(true);
// Never send errors to clients (path/stack-trace disclosure, corrupts XML output); log instead.
ini_set("display_errors", 0);
ini_set("log_errors", 1);
$_ftr_request_start = microtime(true);

if (!defined('_FF_FTR_MODE')) define('_FF_FTR_MODE', 'full');

if (_FF_FTR_MODE === 'simple') {
	$_REQUEST = array_merge($_GET, $_POST);
} else {
	$_REQUEST = $_GET;
}

// set include path
set_include_path(realpath(dirname(__FILE__).'/libraries').PATH_SEPARATOR.get_include_path());
// Autoloading of classes allows us to include files only when they're
// needed. If we've got a cached copy, for example, only Zend_Cache is loaded.
function autoload($class_name) {
	static $dir = null;
	if ($dir === null) $dir = dirname(__FILE__).'/libraries/';
	static $mapping = array(
		// Include FeedCreator for RSS/Atom creation
		'FeedWriter' => 'feedwriter/FeedWriter.php',
		'FeedItem' => 'feedwriter/FeedItem.php',
		'FeedWriter\\Feed' => 'feedwriter/upstream/Feed.php',
		'FeedWriter\\Item' => 'feedwriter/upstream/Item.php',
		'FeedWriter\\RSS2' => 'feedwriter/upstream/RSS2.php',
		'FeedWriter\\InvalidOperationException' => 'feedwriter/upstream/InvalidOperationException.php',
		// Include ContentExtractor and Readability for identifying and extracting content from URLs
		'ContentExtractor' => 'content-extractor/ContentExtractor.php',
		'SiteConfig' => 'content-extractor/SiteConfig.php',
		'Readability' => 'readability/Readability.php',
		// Include Humble HTTP Agent to allow parallel requests and response caching
		'HumbleHttpAgent' => 'humble-http-agent/HumbleHttpAgent.php',
		'SimplePie_HumbleHttpAgent' => 'humble-http-agent/SimplePie_HumbleHttpAgent.php',
		'CookieJar' => 'humble-http-agent/CookieJar.php',
		'HumbleHttpAgentDummy' => 'humble-http-agent/HumbleHttpAgentDummy.php',
		// Include Zend Cache to improve performance (cache results)
		'Zend_Cache' => 'Zend/Cache.php',
		// Language detect
		'Text_LanguageDetect' => 'language-detect/LanguageDetect.php',
		// HTML5 PHP (can't be used unless PHP version is >= 5.3)
		'Masterminds\HTML5' => 'html5php/HTML5.php',		
		// htmLawed - used if XSS filter is enabled (xss_filter)
		'htmLawed' => 'htmLawed/htmLawed.php',
		// Disable SimplePie sanitization
		'DisableSimplePieSanitize' => 'DisableSimplePieSanitize.php',
		// Host matching for the allowed_hosts option
		'HostList' => 'HostList.php',
		// srcset parsing and URL rewriting
		'Srcset' => 'Srcset.php',
		// Title, author and date from JSON-LD Article data
		'JsonLd' => 'JsonLd.php',
		// Plain text output (&content=text)
		'HtmlToText' => 'HtmlToText.php'
	);
	if (isset($mapping[$class_name])) {
		debug("** Loading class $class_name ({$mapping[$class_name]})");
		require $dir.$mapping[$class_name];
		return true;
	} else {
		return false;
	}
}
spl_autoload_register('autoload');
require dirname(__FILE__).'/libraries/simplepie/autoloader.php';
require dirname(__FILE__).'/libraries/html5php/autoloader.php';

////////////////////////////////
// Load config file
////////////////////////////////
require dirname(__FILE__).'/config.php';

////////////////////////////////
// Prevent indexing/following by search engines because:
// 1. The content is already public and presumably indexed (why create duplicates?)
// 2. Not doing so might increase number of requests from search engines, thus increasing server load
// Note: feed readers and services such as Yahoo Pipes will not be affected by this header.
// Note: Using Disallow in a robots.txt file will be more effective (search engines will check
// that before even requesting makefulltextfeed.php).
////////////////////////////////
header('X-Robots-Tag: noindex, nofollow');

////////////////////////////////
// Content security headers
////////////////////////////////
header("Content-Security-Policy: default-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; style-src 'self'; img-src http: https:");

////////////////////////////////
// Check if service is enabled
////////////////////////////////
if (!$options->enabled) { 
	die('The full-text RSS service is currently disabled'); 
}

//////////////////////////////////
// Enable Cross-Origin Resource Sharing (CORS)
//////////////////////////////////
if ($options->cors) header('Access-Control-Allow-Origin: *');

////////////////////////////////
// Debug mode?
// See the config file for debug options.
////////////////////////////////
$debug_mode = false;
$debug_show_raw_html = false;
$debug_show_parsed_html = false;
if (isset($_REQUEST['debug'])) {
	if ($options->debug === true || $options->debug == 'user') {
		$debug_mode = true;
	} elseif ($options->debug == 'admin') {
		require_once dirname(__FILE__).'/admin/session_csrf.php';
		ftr_start_session($options);
		$debug_mode = (@$_SESSION['auth'] == 1);
	}
	if ($debug_mode) {
		header('Content-Type: text/plain; charset=utf-8');
		$debug_show_raw_html = ($_REQUEST['debug'] === 'rawhtml');
		$debug_show_parsed_html = ($_REQUEST['debug'] === 'parsedhtml');
	} else {
		if ($options->debug == 'admin') {
			die('You must be logged in to the <a href="admin/">admin area</a> to see debug output.');
		} else {
			die('Debugging is disabled.');
		}
	}
}

////////////////////////////////
// Check for APC
////////////////////////////////
$options->apc = $options->apc && function_exists('apc_add');
if ($options->apc) {
	debug('APC is enabled and available on server');
} else {
	debug('APC is disabled or not available on server');
}

////////////////////////////////
// Check for smart cache
////////////////////////////////
$options->smart_cache = $options->smart_cache && function_exists('apc_inc');

////////////////////////////////
// Check for feed URL
////////////////////////////////
if (!isset($_REQUEST['url'])) { 
	die('No URL supplied'); 
}
if (!is_string($_REQUEST['url'])) {
	http_response_code(400);
	die('Invalid URL supplied');
}
$url = trim($_REQUEST['url']);
if (strtolower(substr($url, 0, 6)) == 'sec://') {
	$url = 'https://'.substr($url, 6);
} elseif (strtolower(substr($url, 0, 7)) == 'feed://') {
	$url = 'http://'.substr($url, 7);
}
if (preg_match('!^[a-z][a-z0-9+.\-]*://!i', $url) && !preg_match('!^https?://.+!i', $url)) {
	http_response_code(400);
	die('Invalid URL supplied');
}
if (!preg_match('!^https?://.+!i', $url)) {
	$url = 'http://'.$url;
}
$url = validate_url($url);
if (!$url) { http_response_code(400); die('Invalid URL supplied'); }

debug("Supplied URL: $url");

/////////////////////////////////
// Redirect to hide API key
// (if in 'full' mode)
/////////////////////////////////
if ((_FF_FTR_MODE == 'full') && isset($_REQUEST['key']) && is_string($_REQUEST['key']) && ($key_index = ftr_find_api_key($_REQUEST['key'], $options->api_keys)) !== false) {
	if (isset($_REQUEST['key_redirect']) && $_REQUEST['key_redirect'] === '0') {
		$_REQUEST['hash'] = sha1($_REQUEST['key'].$url);
		$_REQUEST['key'] = $key_index;
	} else {
		$redirect = get_self_url();
		if ($debug_mode) {
			debug('Redirecting to hide access key, follow URL below to continue');
			debug("Location: $redirect");
		} else {
			header("Location: $redirect");
		}
		exit;
	}
}

///////////////////////////////////////////////
// Set timezone.
// Prevents warnings, but needs more testing - 
// perhaps if timezone is set in php.ini we
// don't need to set it at all...
///////////////////////////////////////////////
if (!ini_get('date.timezone') || !@date_default_timezone_set(ini_get('date.timezone'))) {
	date_default_timezone_set('UTC');
}

///////////////////////////////////////////////
// Should we treat input URL as feed or HTML? 
///////////////////////////////////////////////
$accept = 'auto';
if (isset($_REQUEST['accept']) && is_string($_REQUEST['accept']) && in_array(strtolower($_REQUEST['accept']), array('html', 'feed', 'auto'), true)) {
	$accept = strtolower($_REQUEST['accept']);
} elseif (isset($_REQUEST['html']) && is_string($_REQUEST['html']) && ($_REQUEST['html'] === '1' || $_REQUEST['html'] === 'true')) {
	$accept = 'html';
}

///////////////////////////////////////////////
// User-submitted site config 
///////////////////////////////////////////////
$user_submitted_config = null;
if (isset($_REQUEST['siteconfig'])) {
	$user_submitted_config = is_string($_REQUEST['siteconfig']) ? $_REQUEST['siteconfig'] : '';
	if (!$options->user_submitted_config && $user_submitted_config) {
		die('User-submitted site configs are currently disabled. Please remove the siteconfig parameter.');
	}
}

///////////////////////////////////////////////
// Check if valid key supplied
///////////////////////////////////////////////
$valid_key = false;
$key_index = false;
// first check for hidden key using hash (key (int) + hash parameters) (can appear in both simple and full modes)
if (isset($_REQUEST['key']) && is_string($_REQUEST['key']) && isset($_REQUEST['hash']) && is_string($_REQUEST['hash']) && isset($options->api_keys[(int)$_REQUEST['key']])) {
	$valid_key = hash_equals(sha1($options->api_keys[(int)$_REQUEST['key']].$url), $_REQUEST['hash']);
	if ($valid_key) $key_index = (int)$_REQUEST['key'];
}
// next check for full key (string) passed in request (only simple mode)
if (!$valid_key && _FF_FTR_MODE === 'simple' && isset($_REQUEST['key']) && is_string($_REQUEST['key'])) {
	$key_index = ftr_find_api_key($_REQUEST['key'], $options->api_keys);
	if ($key_index !== false) $valid_key = true;
}
if (!$valid_key && $options->key_required) {
	die('A valid key must be supplied'); 
}
if (!$valid_key && isset($_REQUEST['key']) && $_REQUEST['key'] !== '') {
	die('The entered key is invalid');
}

if (file_exists('custom_init.php')) require 'custom_init.php';

///////////////////////////////////////////////
// Check URL against list of blacklisted URLs
///////////////////////////////////////////////
if (!url_allowed($url)) { http_response_code(403); die($options->blocked_message); }

// Refuse targets the SSRF guard will not fetch (loopback, private, metadata, bad port...).
// Generic message on purpose: do not reveal which check failed or what the host resolves to.
require_once dirname(__FILE__).'/libraries/SafeHttpUrl.php';
if (!isset($_REQUEST['inputhtml']) && SafeHttpUrl::resolve($url) === false) {
	http_response_code(400);
	die('This URL cannot be fetched');
}

///////////////////////////////////////////////
// Max entries
// see config.php to find these values
///////////////////////////////////////////////
if (isset($_REQUEST['max']) && is_scalar($_REQUEST['max'])) {
	$max = (int)$_REQUEST['max'];
	if ($valid_key) {
		$max = min($max, (int)$options->max_entries_with_key);
	} else {
		$max = min($max, (int)$options->max_entries);
	}
} else {
	if ($valid_key) {
		$max = (int)$options->default_entries_with_key;
	} else {
		$max = (int)$options->default_entries;
	}
}
// SimplePie::get_items(0, 0) returns ALL items unbounded; always clamp >= 1.
$max = max(1, $max);

///////////////////////////////////////////////
// Link handling
///////////////////////////////////////////////
if (isset($_REQUEST['links']) && is_string($_REQUEST['links']) && in_array($_REQUEST['links'], array('preserve', 'footnotes', 'remove'), true)) {
	$links = $_REQUEST['links'];
} else {
	$links = 'preserve';
}

///////////////////////////////////////////////
// Image handling
///////////////////////////////////////////////
$images = true;
if (isset($_REQUEST['images']) && is_string($_REQUEST['images']) && in_array($_REQUEST['images'], array('0', 'remove'), true)) {
	$images = false;
}

///////////////////////////////////////////////
// Favour item titles in feed?
///////////////////////////////////////////////
$favour_feed_titles = true;
if ($options->favour_feed_titles == 'user') {
	$favour_feed_titles = (!isset($_REQUEST['use_extracted_title']) || $_REQUEST['use_extracted_title'] === '0');
} else {
	$favour_feed_titles = $options->favour_feed_titles;
}

///////////////////////////////////////////////
// Favour effective URL
///////////////////////////////////////////////
$favour_effective_url = false;
if ($options->favour_effective_url == 'user') {
	$favour_effective_url = (isset($_REQUEST['use_effective_url']) && $_REQUEST['use_effective_url'] !== '0');
} else {
	$favour_effective_url = $options->favour_effective_url;
}

///////////////////////////////////////////////
// Include full content in output?
///////////////////////////////////////////////
if ($options->content === 'user') {
	if (isset($_REQUEST['content']) && $_REQUEST['content'] === '0') {
		$options->content = false;
	} else {
		$options->content = true;
	}
}

///////////////////////////////////////////////
// Plain text output? &content=text (wrap at 70 characters) or &content=text80 (wrap at 80)
// HTML5 serialisation is always used since 3.9 (the html5_output option is gone), so
// &content=html5 and &content=1 are accepted and change nothing.
///////////////////////////////////////////////
$content_text_width = null;
if (isset($_REQUEST['content'])) {
	$content_text_width = HtmlToText::widthFromParameter($_REQUEST['content']);
}

///////////////////////////////////////////////
// Include summaries in output?
///////////////////////////////////////////////
if ($options->summary === 'user') {
	if (isset($_REQUEST['summary']) && $_REQUEST['summary'] === '1') {
		$options->summary = true;
	} else {
		$options->summary = false;
	}
}

///////////////////////////////////////////////
// Exclude items if extraction fails
///////////////////////////////////////////////
if ($options->exclude_items_on_fail === 'user') {
	$exclude_on_fail = (isset($_REQUEST['exc']) && ($_REQUEST['exc'] == '1'));
} else {
	$exclude_on_fail = $options->exclude_items_on_fail;
}

///////////////////////////////////////////////
// Detect language
///////////////////////////////////////////////
if ($options->detect_language === 'user') {
	if (isset($_REQUEST['lang']) && is_scalar($_REQUEST['lang'])) $_REQUEST['l'] = $_REQUEST['lang'];
	if (isset($_REQUEST['l']) && is_scalar($_REQUEST['l'])) {
		$detect_language = (int)$_REQUEST['l'];
	} else {
		$detect_language = 1;
	}
} else {
	$detect_language = $options->detect_language;
}

$use_cld = extension_loaded('cld');

/////////////////////////////////////
// Check for valid format
// (stick to RSS (or RSS as JSON) for the time being)
/////////////////////////////////////
if (isset($_REQUEST['format']) && $_REQUEST['format'] === 'json') {
	$format = 'json';
} else {
	$format = 'rss';
}

/////////////////////////////////////
// Should we do XSS filtering?
/////////////////////////////////////
if ($options->xss_filter === 'user') {
	$xss_filter = isset($_REQUEST['xss']) && $_REQUEST['xss'] !== '0';
} else {
	$xss_filter = $options->xss_filter;
}
if (!$xss_filter && (isset($_REQUEST['xss']) && $_REQUEST['xss'] !== '0')) {
	die('XSS filtering is disabled in config');
}

/////////////////////////////////////
// Check for JSONP (disabled by default)
/////////////////////////////////////
$callback = null;
if ($format == 'json' && isset($_REQUEST['callback']) && $_REQUEST['callback'] !== '') {
	if (empty($options->allow_jsonp)) {
		http_response_code(400);
		die('JSONP is disabled');
	}
	if (!is_string($_REQUEST['callback'])) {
		http_response_code(400);
		die('Invalid JSONP callback');
	}
	$callback = trim($_REQUEST['callback']);
	if (strlen($callback) > 128 || !preg_match('/^[a-zA-Z_$][0-9a-zA-Z_$]*(?:\.[a-zA-Z_$][0-9a-zA-Z_$]*)*$/', $callback)) {
		http_response_code(400);
		die('Invalid JSONP callback');
	}
	$_reserved_js = array(
		'break', 'case', 'catch', 'class', 'const', 'continue', 'debugger', 'default', 'delete',
		'do', 'else', 'enum', 'export', 'extends', 'false', 'finally', 'for', 'function', 'if',
		'implements', 'import', 'in', 'instanceof', 'interface', 'let', 'new', 'null', 'package',
		'private', 'protected', 'public', 'return', 'static', 'super', 'switch', 'this', 'throw',
		'true', 'try', 'typeof', 'var', 'void', 'while', 'with', 'yield'
	);
	foreach (explode('.', $callback) as $_identifier) {
		if (in_array($_identifier, $_reserved_js, true)) {
			http_response_code(400);
			die('Invalid JSONP callback');
		}
	}
	unset($_reserved_js, $_identifier);
	debug("JSONP callback: $callback");
}

///////////////////////////////////////////////
// Override default HTML parser?
///////////////////////////////////////////////
$parser = null;
if ($options->allow_parser_override && isset($_REQUEST['parser']) && is_string($_REQUEST['parser']) && in_array($_REQUEST['parser'], $options->allowed_parsers, true)) {
	$parser = $_REQUEST['parser'];
}

///////////////////////////////////////////////
// Use proxy?
///////////////////////////////////////////////
$proxy = false;
if (!empty($options->proxy_servers)) {
	if (isset($_REQUEST['proxy'])) {
		// We're choosing proxy based on &proxy value (unless it's not allowed...)
		if (!$options->allow_proxy_override) die('Proxy overriding is disabled.');
		if (!is_string($_REQUEST['proxy'])) die('Proxy not recognised.');
		$proxy = $_REQUEST['proxy'];
		if ($proxy === '0') {
			$proxy = false;
		} elseif ($proxy === '1') {
			$proxy = true; // random
		}
	} else {
		// We'll use proxy based on config setting
		$proxy = $options->proxy;
	}
	// Is it a valid value (false, true, or one of the proxies in config)
	if ($proxy !== false && $proxy !== true && !in_array($proxy, array_keys($options->proxy_servers))) {
		die('Proxy not recognised.');
	}
	if ($proxy === false) {
		debug('Proxy will not be used');
	} else {
		if ($proxy === true) {
			$proxy = array_rand($options->proxy_servers);
		}
		if (is_string($options->proxy_servers[$proxy]) && $options->proxy_servers[$proxy] === 'direct') {
			debug('Proxy will not be used');
			$proxy = false;
		} else {
			debug('Proxy '.$proxy.' will be used.');
			$proxy = $options->proxy_servers[$proxy];
		}
	}
}

//////////////////////////////////
// Has the HTML been given in the request?
//////////////////////////////////
if (isset($_REQUEST['inputhtml']) && is_string($_REQUEST['inputhtml']) && _FF_FTR_MODE == 'simple') {
	// disable multi-page processing (what we have is what we have)
	$options->singlepage = false;
	$options->multipage = false;
	// disable disk caching 
	$options->caching = false;
}

//////////////////////////////////
// Check for cached copy
//////////////////////////////////
if ($options->caching) {
	debug('Caching is enabled...');
	$cache_id = hash('sha256', json_encode(array(
		'v' => 3, // bumped for 3.9 parity changes (default parser, srcset, images=0, text output)
		'max' => (int)$max,
		'url' => (string)$url,
		'valid_key' => (bool)$valid_key,
		'accept' => (string)$accept,
		'links' => (string)$links,
		'images' => (bool)$images,
		'favour_feed_titles' => (bool)$favour_feed_titles,
		'content' => (bool)$options->content,
		'text_width' => $content_text_width,
		'summary' => (bool)$options->summary,
		'xss_filter' => (bool)$xss_filter,
		'favour_effective_url' => (bool)$favour_effective_url,
		'exclude_on_fail' => (bool)$exclude_on_fail,
		'format' => (string)$format,
		'detect_language' => (string)$detect_language,
		'parser' => (string)$parser,
		'default_parser' => (string)$options->default_parser,
		'user_submitted_config' => (string)$user_submitted_config,
		'mode' => (string)_FF_FTR_MODE,
		'multipage' => (bool)$options->multipage,
		'max_multipage' => (int)($options->max_multipage ?? 10),
		'singlepage' => (bool)$options->singlepage,
		'keep_enclosures' => (bool)$options->keep_enclosures,
		'remove_native_ads' => (bool)$options->remove_native_ads,
	)));
	$check_cache = true;
	if ($options->apc && $options->smart_cache) {
		apc_add("cache.$cache_id", 0, $options->cache_time*60);
		$apc_cache_hits = (int)apc_fetch("cache.$cache_id");
		$check_cache = ($apc_cache_hits >= 2);
		apc_inc("cache.$cache_id");
		if ($check_cache) {
			debug('Cache key found in APC, we\'ll try to load cache file from disk');
		} else {
			debug('Cache key not found in APC');
		}
	}
	if ($check_cache) {
		$cache = get_cache();
		if ($data = $cache->load($cache_id)) {
			if ($debug_mode) {
				debug('Loaded cached copy');
				exit;
			}
			ftr_send_cache_headers();
			if ($format == 'json') {
				if ($callback === null) {
					header('Content-type: application/json; charset=UTF-8');
				} else {
					header('Content-type: application/javascript; charset=UTF-8');
				}
				header('X-content-type-options: nosniff');
			} else {
				header('Content-type: text/xml; charset=UTF-8');
				header('X-content-type-options: nosniff');
			}
			if (headers_sent()) die('Some data has already been output, can\'t send RSS file');
			if ($callback) {
				echo "$callback($data);";
			} else {
				echo $data;
			}
			exit;
		}
	}
}

//////////////////////////////////
// Set cache header
//////////////////////////////////
if (!$debug_mode) {
	ftr_send_cache_headers();
}

//////////////////////////////////
// Set up HTTP agent
//////////////////////////////////
if (isset($_REQUEST['inputhtml']) && is_string($_REQUEST['inputhtml']) && _FF_FTR_MODE == 'simple') {
	// the user has supplied the HTML, so we use the Dummy agent with
	// the given HTML (it will always return this HTML)
	$http = new HumbleHttpAgentDummy($_REQUEST['inputhtml']);
} else {
	$_ftr_max_wall = isset($options->max_wall_time) ? max(0, (int)$options->max_wall_time) : 50;
	$_ftr_deadline = ($_ftr_max_wall > 0) ? ($_ftr_request_start + $_ftr_max_wall) : 0.0;
	$_req_options = array(
		'timeout' => max(1, (int)($options->http_timeout ?? 15)),
		'low_speed_limit' => isset($options->http_low_speed_limit) ? max(0, (int)$options->http_low_speed_limit) : 1024,
		'low_speed_time' => isset($options->http_low_speed_time) ? max(0, (int)$options->http_low_speed_time) : 10,
		'deadline' => $_ftr_deadline,
		'max_response_bytes' => max(1024, (int)($options->max_response_bytes ?? HumbleHttpAgent::MAX_RESPONSE_BYTES)),
		'max_redirects' => max(0, min(10, (int)($options->max_redirects ?? HumbleHttpAgent::MAX_REDIRECTS))),
		'max_parallel_requests' => max(1, min(20, (int)($options->max_parallel_requests ?? 5))),
	);
	if ($proxy !== false) {
		$_req_options['proxyhost'] = $proxy['host'];
		if (isset($proxy['auth'])) {
			$_req_options['proxyauth'] = $proxy['auth'];
		}
	}
	$http = new HumbleHttpAgent($_req_options);
	$http->debug = $debug_mode;
	// User agents can now be set in site config files using the http_header directive
	//$http->userAgentMap = $options->user_agents;
	$http->headerOnlyTypes = array_keys($options->content_type_exc);
	$http->rewriteUrls = $options->rewrite_url;
	unset($_req_options);
}

//////////////////////////////////
// Set up Content Extractor
//////////////////////////////////
$extractor = new ContentExtractor(dirname(__FILE__).'/site_config/custom', dirname(__FILE__).'/site_config/standard');
$extractor->debug = $debug_mode;
SiteConfig::$debug = $debug_mode;
SiteConfig::use_apc($options->apc);
$extractor->fingerprints = $options->fingerprints;
$extractor->allowedParsers = $options->allowed_parsers;
// Default parser (3.9.5: html5php). Falls back to libxml if the configured one is not allowed.
$_default_parser = in_array($options->default_parser, $options->allowed_parsers, true) ? $options->default_parser : 'libxml';
$extractor->defaultParser = $_default_parser;
SiteConfig::$global_default_parser = $_default_parser;
unset($_default_parser);
$extractor->parserOverride = $parser;
if (!$images) $extractor->stripImages = true;
if ($options->user_submitted_config && $user_submitted_config) {
	$extractor->setUserSubmittedConfig($user_submitted_config);
}
$http->siteConfigBuilder = $extractor;

////////////////////////////////
// Get RSS/Atom feed
////////////////////////////////
if ($accept !== 'html') {
	debug('--------');
	debug("Attempting to process URL as feed");
	// Send user agent header showing PHP (prevents a HTML response from feedburner)
	$http->userAgentDefault = HumbleHttpAgent::UA_PHP;
	// configure SimplePie HTTP extension class to use our HumbleHttpAgent instance
	SimplePie_HumbleHttpAgent::set_agent($http);
	$feed = new \SimplePie\SimplePie();
	// some feeds use the text/html content type - force_feed tells SimplePie to process anyway
	$feed->force_feed(true);
	// Registry calls replace set_file_class()/set_sanitize_class(), deprecated since SimplePie 1.3
	// (they raise E_USER_DEPRECATED). The third argument keeps the legacy-class behaviour.
	$feed->get_registry()->register(\SimplePie\File::class, 'SimplePie_HumbleHttpAgent', true);
	$feed->get_registry()->register(\SimplePie\Sanitize::class, 'DisableSimplePieSanitize', true);
	// need to assign this manually it seems
	$feed->sanitize = new DisableSimplePieSanitize();
	//$feed->set_feed_url($url); // colons appearing in the URL's path get encoded
	$feed->feed_url = $url;
	$feed->set_autodiscovery_level(\SimplePie\SimplePie::LOCATOR_NONE);
	$feed->set_timeout(20);
	$feed->enable_cache(false);
	$feed->set_stupidly_fast(true);
	$feed->enable_order_by_date(false); // we don't want to do anything to the feed
	$feed->set_url_replacements(array());
	// initialise the feed
	// the @ suppresses notices which on some servers causes a 500 internal server error
	$result = @$feed->init();
	//$feed->handle_content_type();
	//$feed->get_title();
	if ($result && (!is_array($feed->data) || count($feed->data) == 0)) {
		die('Sorry, no feed items found');
	} elseif (!$result && $accept === 'feed') {
		die('Sorry, couldn\'t parse as feed');
	}
	// from now on, we'll identify ourselves as a browser
	$http->userAgentDefault = HumbleHttpAgent::UA_BROWSER;
}

////////////////////////////////////////////////////////////////////////////////
// Our given URL is not a feed, so let's create our own feed with a single item:
// the given URL. This basically treats all non-feed URLs as if they were
// single-item feeds.
////////////////////////////////////////////////////////////////////////////////
$isDummyFeed = false;
if ($accept === 'html' || !$result) {
	debug('--------');
	debug("Constructing a single-item feed from URL");
	$isDummyFeed = true;
	unset($feed, $result);
	// create single item dummy feed object
	class DummySingleItemFeed {
		public $item;
		function __construct($url) { $this->item = new DummySingleItem($url); }
		public function get_title() { return ''; }
		public function get_description() { return 'Content extracted from '.$this->item->url; }
		public function get_link() { return $this->item->url; }
		public function get_language() { return false; }
		public function get_image_url() { return false; }
		public function get_items($start=0, $max=1) { return array(0=>$this->item); }
		public function get_channel_tags($namespace='', $tag='') { return null; }
	}
	class DummySingleItem {
		public $url;
		function __construct($url) { $this->url = $url; }
		public function get_permalink() { return $this->url; }
		public function get_title() { return null; }
		public function get_date($format='') { return false; }
		public function get_author($key=0) { return null; }
		public function get_authors() { return null; }
		public function get_description() { return ''; }
		public function get_enclosure($key=0, $prefer=null) { return null; }
		public function get_enclosures() { return null; }
		public function get_categories() { return null; }
		public function get_item_tags($namespace='', $tag='') { return null; }		
	}
	$feed = new DummySingleItemFeed($url);
}

////////////////////////////////////////////
// Create full-text feed
////////////////////////////////////////////
$output = new FeedWriter();
if (_FF_FTR_MODE === 'simple') $output->enableSimpleJson();
//$feed_title = $feed->get_title();
//echo $feed_title; exit;
$output->setTitle(sanitize_plain_title($feed->get_title()));
$output->setDescription(sanitize_plain_title($feed->get_description()));
$output->setXsl('css/feed.xsl'); // Chrome uses this, most browsers ignore it
$ttl = $feed->get_channel_tags(\SimplePie\SimplePie::NAMESPACE_RSS_20, 'ttl');
if ($ttl !== null) {
	$ttl = (int)$ttl[0]['data'];
	$output->setTtl($ttl);
}
$_self_url = get_self_url();
$output->setSelf($_self_url);
$output->setAlternate($url, 'Source URL');
$output->setRelated('http://www.subtome.com/#/subscribe?feeds='.urlencode($_self_url).'&back='.urlencode($_self_url), 'Subscribe to feed');
unset($_self_url);
$output->setLink(FeedWriter::sanitizeHttpUrl($feed->get_link())); // Google Reader uses this for pulling in favicons
if (($img_url = FeedWriter::sanitizeHttpUrl($feed->get_image_url())) !== '') {
	$output->setImage(sanitize_plain_title($feed->get_title()), FeedWriter::sanitizeHttpUrl($feed->get_link()), $img_url);
}

////////////////////////////////////////////
// Loop through feed items
////////////////////////////////////////////
$items = $feed->get_items(0, $max);	
// Request all feed items in parallel (if supported)
$urls_sanitized = array();
$urls = array();
foreach ($items as $key => $item) {
	$permalink = htmlspecialchars_decode(trim((string)$item->get_permalink()));
	// Colons in URL path segments get encoded by SimplePie, yet some sites expect them unencoded
	$permalink = str_replace('%3A', ':', $permalink);
	$permalink = FeedWriter::sanitizeHttpUrl($permalink);
	if ($permalink !== '') {
		if (!url_allowed($permalink)) {
			debug('URL blocked, skipping...');
			$permalink = false;
		} else {
			$urls_sanitized[] = $permalink;
		}
	} else {
		$permalink = false;
	}
	$urls[$key] = $permalink;
}
debug('--------');
debug('Fetching feed items');
$http->fetchAll($urls_sanitized);
//$http->cacheAll();

// count number of items added to full feed
$item_count = 0;

foreach ($items as $key => $item) {
	libxml_clear_errors();
	// Reset extractor and per-item response metadata so failed fetches or non-HTML items never inherit the previous item's state.
	$extractor->reset();
	$mime_info = array();
	$item_date = null;
	$item_authors = array();
	$item_opengraph = array();
	$item_twitter_card = array();
	$item_language = null;
	$item_native_ad = false;
	debug('--------');
	debug('Processing feed item '.($item_count+1));
	$do_content_extraction = true;
	$extract_result = false;
	$text_sample = null;
	$permalink = $urls[$key];
	// Reset per item: $effective_url is only set when this item's fetch succeeds, and a stale
	// value from the previous item must not be reported as this item's dc:identifier.
	$effective_url = null;
	debug("Item URL: $permalink");
	$extracted_title = '';
	$feed_item_title = $item->get_title();
	if ($feed_item_title !== null) {
		$feed_item_title = sanitize_plain_title($feed_item_title);
	}
	$newitem = $output->createNewItem();
	$newitem->setTitle($feed_item_title);
	$safe_item_link = ($permalink !== false) ? FeedWriter::sanitizeHttpUrl($permalink) : FeedWriter::sanitizeHttpUrl($item->get_permalink());
	if ($safe_item_link !== '') {
		$newitem->setLink($safe_item_link);
	}
	// Status codes to accept (200 range)
	// Some sites might return correct content with error status codes
	// e.g. prospectmagazine.co.uk returns 403 - in some earlier versions of FTR we accepted a wider range of status codes
	// to allow for such cases:
	//if ($permalink && ($response = $http->get($permalink, true)) && ($response['status_code'] < 300 || $response['status_code'] > 400)) {
	// With the introduction of proxy support in 3.3, we're limiting range of acceptable status codes to avoid proxy
	// errors being treated as valid responses.
	if ($permalink && ($response = $http->get($permalink, true)) && ($response['status_code'] < 300)) {
		$effective_url = $response['effective_url'];
		if (!url_allowed($effective_url)) {
			debug('URL blocked, skipping...');
			continue;
		}
		// check if action defined for returned Content-Type
		$mime_info = get_mime_action_info($response['headers']);
		if (isset($mime_info['action'])) {
			if ($mime_info['action'] == 'exclude') {
				continue; // skip this feed item entry
			} elseif ($mime_info['action'] == 'link') {
				$_esc_eff_url = htmlspecialchars(FeedWriter::sanitizeHttpUrl($effective_url), ENT_QUOTES, 'UTF-8');
				$_esc_mime_name = htmlspecialchars((string)$mime_info['name'], ENT_QUOTES, 'UTF-8');
				if ($mime_info['type'] == 'image') {
					$html = "<a href=\"$_esc_eff_url\"><img src=\"$_esc_eff_url\" alt=\"$_esc_mime_name\" /></a>";
				} else {
					$html = "<a href=\"$_esc_eff_url\">Download $_esc_mime_name</a>";
				}
				unset($_esc_eff_url, $_esc_mime_name);
				$extracted_title = sanitize_plain_title($mime_info['name']);
				$do_content_extraction = false;
			}
		}
		if ($do_content_extraction) {
			$html = $response['body'];
			// remove strange things
			$html = str_replace('</[>', '', $html);
			$html = convert_to_utf8($html, $response['headers']);
			// if user has asked to see raw HTML from remote server, show it and exit.
			if ($debug_show_raw_html) {
				debug("Here are the HTTP response headers from the remote server:");
				echo $response['headers'];
				debug("Here's the raw HTML (after attempted UTF-8 conversion):");
				die($html);
			}
			unset($response);
			// check site config for single page URL - fetch it if found
			$is_single_page = false;
			if ($options->singlepage && ($single_page_response = get_single_page($item, $html, $effective_url))) {
				$is_single_page = true;
				$effective_url = $single_page_response['effective_url'];
				// check if action defined for returned Content-Type
				$mime_info = get_mime_action_info($single_page_response['headers']);
				if (isset($mime_info['action'])) {
					if ($mime_info['action'] == 'exclude') {
						unset($single_page_response, $html);
						continue; // skip this feed item entry
					} elseif ($mime_info['action'] == 'link') {
						$_esc_eff_url = htmlspecialchars(FeedWriter::sanitizeHttpUrl($effective_url), ENT_QUOTES, 'UTF-8');
						$_esc_mime_name = htmlspecialchars((string)$mime_info['name'], ENT_QUOTES, 'UTF-8');
						if ($mime_info['type'] == 'image') {
							$html = "<a href=\"$_esc_eff_url\"><img src=\"$_esc_eff_url\" alt=\"$_esc_mime_name\" /></a>";
						} else {
							$html = "<a href=\"$_esc_eff_url\">Download $_esc_mime_name</a>";
						}
						unset($_esc_eff_url, $_esc_mime_name);
						$extracted_title = sanitize_plain_title($mime_info['name']);
						$do_content_extraction = false;
					}
				}
				if ($do_content_extraction) {
					$html = $single_page_response['body'];
					// remove strange things
					$html = str_replace('</[>', '', $html);	
					$html = convert_to_utf8($html, $single_page_response['headers']);
					debug("Retrieved single-page view from $effective_url");
				}
				unset($single_page_response);
			}
		} else {
			unset($response);
		}
		if ($do_content_extraction) {
			debug('--------');
			debug('Attempting to extract content');
			$extract_result = $extractor->process($html, $effective_url);
			unset($html);
			$readability = $extractor->readability;
			// if user has asked to see parsed HTML, show it and exit.
			if ($debug_show_parsed_html) {
				debug("Here's the full HTML after it's been parsed by Full-Text RSS:");
				die(make_html($readability->dom->documentElement));
			}
			// is this a native ad?
			if ($extract_result && $extractor->isNativeAd()) {
				debug("This article appears to be a native ad");
				if (!$isDummyFeed && $options->remove_native_ads) {
					continue; // skip this feed item entry
				}
			}
			$base_url = get_base_url($readability->dom, $effective_url);
			if (!$base_url) $base_url = $effective_url;
			$content_block = ($extract_result) ? $extractor->getContent() : null;			
			$extracted_title = ($extract_result) ? sanitize_plain_title($extractor->getTitle()) : '';
			// Snapshot page 1 metadata before multipage processing can call $extractor->process() on page 2+.
			$item_date = $extractor->getDate();
			$item_authors = $extractor->getAuthors();
			$item_opengraph = $extractor->getOpenGraph();
			$item_twitter_card = $extractor->getTwitterCard();
			$item_language = $extractor->getLanguage();
			$item_native_ad = $extractor->isNativeAd();
			// Deal with multi-page articles
			//die('Next: '.$extractor->getNextPageUrl());
			$max_multipage = isset($options->max_multipage) ? max(0, (int)$options->max_multipage) : 10;
			$is_multi_page = (!$is_single_page && $extract_result && $extractor->getNextPageUrl());
			if ($options->multipage && $max_multipage > 0 && $is_multi_page && $options->content) {
				debug('--------');
				debug('Attempting to process multi-page article');
				$multi_page_urls = array();
				$seen_page_urls = array($effective_url);
				$multi_page_content = array();
				$_page_base_url = $base_url;
				while (count($multi_page_urls) < $max_multipage && ($next_page_url = $extractor->getNextPageUrl())) {
					if (method_exists($http, 'isDeadlineExceeded') && $http->isDeadlineExceeded()) {
						debug('Request wall-clock deadline reached during multipage traversal');
						$multi_page_content = array();
						break;
					}
					debug('--------');
					debug('Processing next page: '.$next_page_url);
					// If we've got URL, resolve against $_page_base_url
					if ($next_page_url = make_absolute_str($_page_base_url, $next_page_url)) {
						// Stop cleanly without discarding prior pages if pagination loops back to a seen page
						if (in_array($next_page_url, $seen_page_urls, true)) {
							debug('URL already processed (pagination cycle), stopping multipage traversal');
							break;
						}
						if (url_allowed($next_page_url)) {
							$seen_page_urls[] = $next_page_url;
							$multi_page_urls[] = $next_page_url;
							$_prev_ref = $http->referer;
							$response_next = $http->get($next_page_url, true);
							$http->referer = $_prev_ref;
							if ($response_next && $response_next['status_code'] < 300) {
								$_next_eff_url = !empty($response_next['effective_url']) ? $response_next['effective_url'] : $next_page_url;
								if (!url_allowed($_next_eff_url)) {
									unset($response_next);
									debug('Redirected next-page URL blocked by policy');
									$multi_page_content = array();
									break;
								}
								if ($_next_eff_url !== $next_page_url) {
									if (in_array($_next_eff_url, $seen_page_urls, true)) {
										unset($response_next);
										debug('Redirected URL already processed (pagination cycle), stopping multipage traversal');
										break;
									}
									$seen_page_urls[] = $_next_eff_url;
								}
								// make sure mime type is not something with a different action associated
								$page_mime_info = get_mime_action_info($response_next['headers']);
								if (!isset($page_mime_info['action'])) {
									$_next_html = $response_next['body'];
									$_next_headers = $response_next['headers'];
									unset($response_next);
									// remove strange things
									$_next_html = str_replace('</[>', '', $_next_html);
									$_next_html = convert_to_utf8($_next_html, $_next_headers);
									unset($_next_headers);
									$_proc_ok = $extractor->process($_next_html, $_next_eff_url);
									unset($_next_html);
									if ($_proc_ok) {
										$_next_base = get_base_url($extractor->readability->dom, $_next_eff_url);
										$_page_base_url = $_next_base ? $_next_base : $_next_eff_url;
										if ($options->rewrite_relative_urls) {
											$_next_content = $extractor->getContent();
											make_absolute($_page_base_url, $_next_content);
											$multi_page_content[] = $_next_content;
											unset($_next_content);
										} else {
											$multi_page_content[] = $extractor->getContent();
										}
										continue;
									} else { debug('Failed to extract content'); }
								} else { debug('MIME type requires different action'); }
							} else { debug('Failed to fetch URL'); }
							unset($response_next);
						} else { debug('Next-page URL blocked by policy'); }
					} else { debug('Failed to resolve against '.$_page_base_url); }
					// failed to process next_page_url, so cancel further requests
					$multi_page_content = array();
					break;
				}
				// did we successfully deal with this multi-page article?
				if (empty($multi_page_content)) {
					debug('Failed to extract all parts of multi-page article, so not going to include them');
					$_page = $readability->dom->createElement('p');
					$_page->innerHTML = '<em>This article appears to continue on subsequent pages which we could not extract</em>';
					$multi_page_content[] = $_page;
				}
				foreach ($multi_page_content as $_page) {
					$_page = $content_block->ownerDocument->importNode($_page, true);
					$content_block->appendChild($_page);
				}
				unset($multi_page_urls, $seen_page_urls, $multi_page_content, $page_mime_info, $next_page_url, $_page, $_page_base_url, $_next_eff_url, $_next_base, $_proc_ok);
			}
		}
		// use extracted title for both feed and item title if we're using single-item dummy feed
		if ($isDummyFeed) {
			$output->setTitle($extracted_title);
			$newitem->setTitle($extracted_title);
		} else {
			// use extracted title instead of feed item title?
			if (!$favour_feed_titles && $extracted_title != '') {
				debug('Using extracted title in generated feed');
				$newitem->setTitle($extracted_title);
			}
		}
	}
	if ($do_content_extraction) {
		// if we failed to extract content...
		if (!$extract_result) {
			if ($exclude_on_fail && (_FF_FTR_MODE != 'simple')) {
				debug('Failed to extract, so skipping (due to exclude on fail parameter)');
				continue; // skip this and move to next item
			}
			if (_FF_FTR_MODE === 'simple') {
				$html = '';
			} else {
				//TODO: get text sample for language detection
				$html = $options->error_message;
				// keep the original item description
				$html .= $item->get_description();
			}
		} else {
			$readability->clean($content_block, 'select');
			if ($options->rewrite_relative_urls) {
				// we've got $base_url already above
				//$base_url = get_base_url($readability->dom);
				//if (!$base_url) $base_url = $effective_url;
				// rewrite URLs
				make_absolute($base_url, $content_block);
			}
			// footnotes
			if (($links == 'footnotes') && (strpos($effective_url, 'wikipedia.org') === false)) {
				$readability->addFootnotes($content_block);
			}
			// normalise
			$content_block->normalize();
			// remove empty text nodes (iterate backwards so live DOMNodeList mutation does not skip siblings)
			for ($_i = $content_block->childNodes->length - 1; $_i >= 0; $_i--) {
				$_n = $content_block->childNodes->item($_i);
				if ($_n->nodeType === XML_TEXT_NODE && trim($_n->textContent) == '') {
					$content_block->removeChild($_n);
				}
			}
			// remove nesting: <div><div><div><p>test</p></div></div></div> = <p>test</p>
			while ($content_block->childNodes->length == 1 && $content_block->firstChild->nodeType === XML_ELEMENT_NODE) {
				// only follow these tag names
				if (!in_array(strtolower($content_block->tagName), array('div', 'article', 'section', 'header', 'footer'))) break;
				//$html = $content_block->firstChild->innerHTML; // FTR 2.9.5
				$content_block = $content_block->firstChild;
			}
			// convert content block to HTML string
			// Need to preserve things like body: //img[@id='feature']
			if (in_array(strtolower($content_block->tagName), array('div', 'article', 'section', 'header', 'footer', 'li', 'td'))) {
				//$html = $content_block->innerHTML;
				$html = make_html($content_block, true); // true = innerHTML
			//} elseif (in_array(strtolower($content_block->tagName), array('td', 'li'))) {
			//	$html = '<div>'.$content_block->innerHTML.'</div>';
			} else {
				//$html = $content_block->ownerDocument->saveXML($content_block); // essentially outerHTML
				$html = make_html($content_block); // outerHTML
			}
			//unset($content_block);
			// post-processing cleanup
			$html = preg_replace('!<p>[\s\h\v]*</p>!u', '', $html);
			$html = str_replace('<p>&nbsp;</p>', '', $html);
			if ($links == 'remove') {
				$html = preg_replace('!<a\s+[^>]*>!', '', $html);
				$html = preg_replace('!</a>!', '', $html);
			}
			// get text sample for language detection
			$_og = $item_opengraph;
			$text_sample = '';
			if (isset($_og['og:title'])) {
				$text_sample .= $_og['og:title'];
			}
			if (isset($_og['og:description'])) {
				$text_sample .= ' '.$_og['og:description'];
			}
			$text_sample .= mb_substr($content_block->textContent, 0, 3000);
			unset($_og);
			$html = make_substitutions($options->message_to_prepend).$html;
			$html .= make_substitutions($options->message_to_append);
		}
	}

	// guid
	$_guid = $safe_item_link;
	$_ispermalink = ($_guid !== '') ? 'true' : null;
	$_g = $item->get_item_tags('', 'guid');
	if (is_array($_g) && count($_g) > 0) {
		$_ispermalink = null;
		$_guid = trim((string)$_g[0]['data']);
		if (isset($_g[0]['attribs']) && isset($_g[0]['attribs']['']) && isset($_g[0]['attribs']['']['isPermaLink'])) {
			$_ispermalink = ($_g[0]['attribs']['']['isPermaLink'] === 'true' && FeedWriter::sanitizeHttpUrl($_guid) !== '') ? 'true' : 'false';
		}
		if (preg_match('/^\s*(javascript|data|vbscript):/i', $_guid)) {
			$_guid = '';
		}
	}
	if ($_guid !== '') {
		if (isset($_ispermalink)) {
			$newitem->addElement('guid', $_guid, array('isPermaLink'=>$_ispermalink));
		} else {
			$newitem->addElement('guid', $_guid);
		}
	}
	unset($_g, $_guid, $_ispermalink);
	
	if ($content_text_width !== null) {
		// Plain text output (&content=text, &content=text80). The converter reads the DOM and emits only text,
		// alt text and link targets, so nothing needs filtering afterwards. It runs on the unfiltered HTML
		// on purpose: htmLawed leaves the text of style elements behind, which would show up as stray CSS.
		$html = HtmlToText::convert($html, $content_text_width);
		// An RSS description is HTML by specification, and readers render it. Text that came from escaped
		// markup on the page (&lt;img onerror=...&gt;) is now literal markup, so escape it again for the feed.
		// JSON is data and keeps the raw text.
		if ($format != 'json') {
			$html = htmlspecialchars($html, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}
	} elseif ($xss_filter) {
		// filter xss?
		debug('Filtering HTML to remove XSS');
		// Drop style/template blocks (including their body text) before htmLawed so denied tags do not leave stray CSS/markup.
		$_stripped = preg_replace('!<(style|template)\b[^>]*>.*?</\1\s*>!is', '', $html);
		if ($_stripped !== null) {
			$html = $_stripped;
		}
		unset($_stripped);
		$html = htmLawed::hl($html, array(
			'safe' => 1,
			'elements' => '*-style-link-meta-form-input-button-select-textarea-template-noscript-base',
			'schemes' => 'href: http, https, mailto; *: http, https',
			'deny_attribute' => 'style',
			'hook_tag' => 'ftr_sanitize_html_tag',
			'comment' => 1,
			'cdata' => 1,
		));
	}

	// add content
	if ($options->summary === true) {
		// get summary
		$summary = '';
		if (!$do_content_extraction) {
			$summary = $html;
		} else {
			// Try to get first few paragraphs
			if (isset($content_block) && ($content_block instanceof DOMElement)) {
				$_paras = $content_block->getElementsByTagName('p');
				foreach ($_paras as $_para) {
					$summary .= preg_replace("/[\n\r\t ]+/", ' ', $_para->textContent).' ';
					if (strlen($summary) > 200) break;
				}
			} else {
				$summary = $html;
			}
		}
		unset($_paras, $_para);
		$summary = get_excerpt($summary);
		$newitem->setDescription($summary);
		if ($options->content) $newitem->setElement('content:encoded', $html);
	} else {
		if ($options->content) $newitem->setDescription($html);
	}
	
	// set date
	if ((int)$item->get_date('U') > 0) {
		$newitem->setDate((int)$item->get_date('U'));
	} elseif ($item_date) {
		$newitem->setDate($item_date);
	}
	
	// add authors
	if ($authors = $item->get_authors()) {
		foreach ($authors as $author) {
			// for some feeds, SimplePie stores author's name as email, e.g. http://feeds.feedburner.com/nymag/intel
			if ($author->get_name() !== null) {
				$newitem->addElement('dc:creator', $author->get_name());
			} elseif ($author->get_email() !== null) {
				$newitem->addElement('dc:creator', $author->get_email());
			}
		}
	} elseif ($authors = $item_authors) {
		//TODO: make sure the list size is reasonable
		foreach ($authors as $author) {
			// TODO: xpath often selects authors from other articles linked from the page.
			// for now choose first item
			$newitem->addElement('dc:creator', $author);
			break;
		}
	}

	// add open graph
	if ($opengraph = $item_opengraph) {
		foreach ($opengraph as $_prop => $_val) {
			$newitem->addElement($_prop, $_val);
		}
	}
	// add Twitter Card
	if ($twitterCard = $item_twitter_card) {
		foreach ($twitterCard as $_prop => $_val) {
			$newitem->addElement($_prop, $_val);
		}
	}
	unset($_prop, $_val);
	
	// add language
	if ($detect_language) {
		$language = $item_language;
		if (!$language) $language = $feed->get_language();
		if (($detect_language == 3 || (!$language && $detect_language == 2)) && $text_sample) {
			try {
				if ($use_cld) {
					// Use PHP-CLD extension
					$php_cld = 'CLD\detect'; // in quotes to prevent PHP 5.2 parse error
					$res = $php_cld($text_sample);
					if (is_array($res) && count($res) > 0) {
						$language = $res[0]['code'];
					}	
				} else {
					//die('what');
					// Use PEAR's Text_LanguageDetect
					if (!isset($l))	{
						$l = new Text_LanguageDetect();
						$l->setNameMode(2); // return ISO 639-1 codes (e.g. "en")
					}
					$l_result = $l->detect($text_sample, 1);
					if (count($l_result) > 0) {
						$language = key($l_result);
						debug('Language detected: '.$language);
					}
				}
			} catch (Exception $e) {
				//die('error: '.$e);	
				// do nothing
			}
		}
		if ($language && (strlen($language) < 7)) {	
			$newitem->addElement('dc:language', $language);
		}
	}
	
	// add MIME type (if it appeared in our exclusions lists)
	if (isset($mime_info['mime'])) $newitem->addElement('dc:format', $mime_info['mime']);
	// add effective URL (URL after redirects)
	if (isset($effective_url)) {
		$_eff_utf8 = mb_check_encoding($effective_url, 'UTF-8') ? $effective_url : mb_convert_encoding($effective_url, 'UTF-8', 'ISO-8859-1');
		$_eff_clean = FeedWriter::sanitizeHttpUrl(remove_url_cruft($_eff_utf8));
		if ($_eff_clean !== '') {
			$newitem->addElement('dc:identifier', $_eff_clean);
			if ($favour_effective_url) $newitem->setLink($_eff_clean);
		}
		unset($_eff_utf8, $_eff_clean);
	} elseif ($safe_item_link !== '') {
		$newitem->addElement('dc:identifier', remove_url_cruft($safe_item_link));
	}
	// is this a native ad?
	if ($item_native_ad) {
		$newitem->addElement('dc:type', 'Native Ad');
	}
	
	// add categories
	if ($categories = $item->get_categories()) {
		foreach ($categories as $category) {
			if ($category->get_label() !== null) {
				$newitem->addElement('category', $category->get_label());
			}
		}
	}
	
	// check for enclosures
	if ($options->keep_enclosures) {
		if ($enclosures = $item->get_enclosures()) {
			foreach ($enclosures as $enclosure) {
				// thumbnails
				foreach ((array)$enclosure->get_thumbnails() as $thumbnail) {
					$_thumb = FeedWriter::sanitizeHttpUrl($thumbnail);
					if ($_thumb !== '') {
						$newitem->addElement('media:thumbnail', '', array('url'=>$_thumb));
					}
				}
				$_enc_link = FeedWriter::sanitizeHttpUrl($enclosure->get_link());
				if ($_enc_link === '') continue;
				$enc = array();
				// Media RSS spec ($enc): http://search.yahoo.com/mrss
				// SimplePie methods ($enclosure): http://simplepie.org/wiki/reference/start#methods4
				$enc['url'] = $_enc_link;
				if ($enclosure->get_length()) $enc['fileSize'] = $enclosure->get_length();
				if ($enclosure->get_type()) $enc['type'] = $enclosure->get_type();
				if ($enclosure->get_medium()) $enc['medium'] = $enclosure->get_medium();
				if ($enclosure->get_expression()) $enc['expression'] = $enclosure->get_expression();
				if ($enclosure->get_bitrate()) $enc['bitrate'] = $enclosure->get_bitrate();
				if ($enclosure->get_framerate()) $enc['framerate'] = $enclosure->get_framerate();
				if ($enclosure->get_sampling_rate()) $enc['samplingrate'] = $enclosure->get_sampling_rate();
				if ($enclosure->get_channels()) $enc['channels'] = $enclosure->get_channels();
				if ($enclosure->get_duration()) $enc['duration'] = $enclosure->get_duration();
				if ($enclosure->get_height()) $enc['height'] = $enclosure->get_height();
				if ($enclosure->get_width()) $enc['width'] = $enclosure->get_width();
				if ($enclosure->get_language()) $enc['lang'] = $enclosure->get_language();
				$newitem->addElement('media:content', '', $enc);
			}
		}
	}
	$output->addItem($newitem);
	unset($html, $response, $content_block);
	$item_count++;
}

// output feed
debug('Done!');
/*
if ($debug_mode) {
	$_apc_data = apc_cache_info('user');
	var_dump($_apc_data); exit;
}
*/
if (!$debug_mode) {
	// If $callback is set, $format also == 'json'. Buffer the body so generateFeed() can send its headers
	// (Content-Type, nosniff) before any output: echoing "$callback(" first made them fail silently.
	if ($callback) ob_start();
	if ($format == 'json') $output->setFormat(($callback === null) ? JSON : JSONP);
	$add_to_cache = $options->caching;
	// is smart cache mode enabled?
	if ($add_to_cache && $options->apc && $options->smart_cache) {
		// yes, so only cache if this is the second request for this URL
		$add_to_cache = ($apc_cache_hits >= 2);
		// purge cache
		if ($options->cache_cleanup > 0) {
			if (rand(1, $options->cache_cleanup) == 1) {
				// apc purge code adapted from from http://www.thimbleopensource.com/tutorials-snippets/php-apc-expunge-script
				$_apc_data = apc_cache_info('user');
				foreach ($_apc_data['cache_list'] as $_apc_item) {
					// APCu keys incompatible with original APC keys, apparently fixed in newer versions, but not in 4.0.4
					// So let's look for those keys and fix here (ctime -> creation_time, key -> info).
					if (isset($_apc_item['ctime'])) $_apc_item['creation_time'] = $_apc_item['ctime'];
					if (isset($_apc_item['key'])) $_apc_item['info'] = $_apc_item['key'];
					if ($_apc_item['ttl'] > 0 && ($_apc_item['ttl'] + $_apc_item['creation_time'] < time())) {
						apc_delete($_apc_item['info']);
					}
				}
			}
		}
	}
	if ($add_to_cache) {
		ob_start();
		$output->generateFeed();
		$output = ob_get_contents();
		ob_end_clean();
		if ($accept === 'html' && $item_count == 0) {
			// do not cache - in case of temporary server glitch at source URL
		} else {
			$cache = get_cache();
			if ($add_to_cache) $cache->save($output, $cache_id);
		}
		echo $output;
	} else {
		$output->generateFeed();
	}
	if ($callback) {
		$_body = ob_get_clean();
		echo "$callback($_body);";
	}
}

///////////////////////////////
// HELPER FUNCTIONS
///////////////////////////////

function ftr_find_api_key($candidate, array $api_keys) {
	if (!is_string($candidate) || $candidate === '') return false;
	$matched = false;
	foreach ($api_keys as $idx => $secret) {
		if (is_string($secret) && $secret !== '' && hash_equals($secret, $candidate)) {
			if ($matched === false) $matched = $idx;
		}
	}
	return $matched;
}

function ftr_send_cache_headers() {
	global $options;
	if ($options->cache_time) {
		header('Cache-Control: public, max-age='.($options->cache_time*60));
		header('Expires: '.gmdate('D, d M Y H:i:s', time()+($options->cache_time*60)).' GMT');
	}
}

function sanitize_plain_title($text) {
	if ($text === null) return '';
	$decoded = htmlspecialchars_decode((string)$text, ENT_QUOTES);
	return trim(strip_tags($decoded));
}

function get_trusted_base_url() {
	global $options;
	if (!empty($options->public_url)) {
		$pub = FeedWriter::sanitizeHttpUrl((string)$options->public_url);
		if ($pub !== '') {
			return rtrim($pub, '/');
		}
	}
	$scheme = is_ssl() ? 'https://' : 'http://';
	$host = '';
	if (!empty($options->trust_forwarded_headers)) {
		if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
			$candidate = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST'])[0]);
			if (preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.\-]+)(?::\d{1,5})?$/', $candidate)) {
				$host = $candidate;
			}
		}
		if ($host === '' && !empty($_SERVER['HTTP_HOST'])) {
			$candidate = trim((string)$_SERVER['HTTP_HOST']);
			if (preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.\-]+)(?::\d{1,5})?$/', $candidate)) {
				$host = $candidate;
			}
		}
	}
	if ($host === '') {
		$serverName = isset($_SERVER['SERVER_NAME']) ? trim((string)$_SERVER['SERVER_NAME']) : '';
		if (!preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.\-]+)$/', $serverName)) {
			$serverName = 'localhost';
		}
		$port = isset($_SERVER['SERVER_PORT']) ? (int)$_SERVER['SERVER_PORT'] : 0;
		$defaultPort = ($scheme === 'https://') ? 443 : 80;
		if ($port > 0 && $port <= 65535 && $port !== $defaultPort) {
			$host = $serverName . ':' . $port;
		} else {
			$host = $serverName;
		}
	}
	return $scheme . $host;
}

function get_self_url() {
	global $options, $url;
	$base = get_trusted_base_url();
	$script = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/makefulltextfeed.php';
	$path = rtrim(str_replace('\\', '/', dirname($script)), '/');
	if (!preg_match('!^/[a-zA-Z0-9_./\-]*$!', $path)) {
		$path = '';
	}
	$_qs_url = (strtolower(substr($url, 0, 7)) == 'http://') ? substr($url, 7) : $url;
	$self = $base.$path.'/makefulltextfeed.php?url='.urlencode($_qs_url);

	// hide API key if we can
	if (isset($_GET['key']) && is_string($_GET['key']) && ($key_index = ftr_find_api_key($_GET['key'], $options->api_keys)) !== false) {
		$_hash = sha1($_GET['key'].$url);
		$self .= '&key='.$key_index;
		$self .= '&hash='.urlencode($_hash);
	} elseif (isset($_GET['key']) && is_string($_GET['key']) && isset($_GET['hash']) && is_string($_GET['hash'])) {
		$self .= '&key='.urlencode($_GET['key']);
		$self .= '&hash='.urlencode($_GET['hash']);
	}
	
	if (isset($_GET['html']) && is_string($_GET['html'])) $self .= '&html='.urlencode($_GET['html']);
	if (isset($_GET['accept']) && is_string($_GET['accept'])) $self .= '&accept='.urlencode($_GET['accept']);		
	if (isset($_GET['max']) && is_scalar($_GET['max'])) $self .= '&max='.(int)$_GET['max'];
	if (isset($_GET['links']) && is_string($_GET['links'])) $self .= '&links='.urlencode($_GET['links']);
	if (isset($_GET['images']) && is_string($_GET['images'])) $self .= '&images='.urlencode($_GET['images']);
	if (isset($_GET['exc']) && is_string($_GET['exc'])) $self .= '&exc='.urlencode($_GET['exc']);
	if (isset($_GET['format']) && is_string($_GET['format'])) $self .= '&format='.urlencode($_GET['format']);
	if (isset($_GET['callback']) && is_string($_GET['callback'])) $self .= '&callback='.urlencode($_GET['callback']);	
	if (isset($_GET['l']) && is_string($_GET['l'])) $self .= '&l='.urlencode($_GET['l']);
	if (isset($_GET['lang']) && is_string($_GET['lang'])) $self .= '&lang='.urlencode($_GET['lang']);
	if (isset($_GET['xss']) && is_string($_GET['xss'])) $self .= ($_GET['xss'] !== '') ? '&xss='.urlencode($_GET['xss']) : '&xss';
	if (isset($_GET['use_extracted_title']) && is_string($_GET['use_extracted_title'])) $self .= ($_GET['use_extracted_title'] !== '') ? '&use_extracted_title='.urlencode($_GET['use_extracted_title']) : '&use_extracted_title';
	if (isset($_GET['use_effective_url']) && is_string($_GET['use_effective_url'])) $self .= ($_GET['use_effective_url'] !== '') ? '&use_effective_url='.urlencode($_GET['use_effective_url']) : '&use_effective_url';
	if (isset($_GET['content']) && is_string($_GET['content'])) $self .= '&content='.urlencode($_GET['content']);
	if (isset($_GET['summary']) && is_string($_GET['summary'])) $self .= '&summary='.urlencode($_GET['summary']);
	if (isset($_GET['debug']) && is_string($_GET['debug'])) $self .= ($_GET['debug'] !== '') ? '&debug='.urlencode($_GET['debug']) : '&debug';
	if (isset($_GET['parser']) && is_string($_GET['parser'])) $self .= '&parser='.urlencode($_GET['parser']);
	if (isset($_GET['proxy']) && is_string($_GET['proxy'])) $self .= '&proxy='.urlencode($_GET['proxy']);
	if (isset($_GET['siteconfig']) && is_string($_GET['siteconfig'])) $self .= '&siteconfig='.urlencode($_GET['siteconfig']);
	return $self;
}

function validate_url($url) {
	if (function_exists('idn_to_ascii')) {
		if ($host = @parse_url($url, PHP_URL_HOST)) {
			if (defined('INTL_IDNA_VARIANT_UTS46')) {
				$puny = idn_to_ascii($host, 0, INTL_IDNA_VARIANT_UTS46);
			} else {
				$puny = idn_to_ascii($host);
			}
			if ($puny !== false && $host != $puny) {
				$pos = strpos($url, $host);
				if ($pos !== false) {
					$url = substr_replace($url, $puny, $pos, strlen($host));
				}
			}
		}
	}
	$url = filter_var($url, FILTER_SANITIZE_URL);
	$test = filter_var($url, FILTER_VALIDATE_URL);
	// deal with bug http://bugs.php.net/51192 (present in PHP 5.2.13 and PHP 5.3.2)
	if ($test === false) {
		$test = filter_var(strtr($url, '-', '_'), FILTER_VALIDATE_URL);
	}
	if ($test !== false && $test !== null && preg_match('!^https?://!i', $url)) {
		return $url;
	} else {
		return false;
	}
}

function get_base_url($dom, $url=null) {
	$xpath = new DOMXPath($dom);
	$base = @$xpath->evaluate('string(//head/base/@href)', $dom);
	if (!$base) return false;
	if (isset($url) && !preg_match('!^https?://!i', $base)) {
		$base = make_absolute_str($url, $base);
	}
	return $base;
}

function is_ssl() {
	global $options;
	if (isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] != '') && (strtolower((string)$_SERVER['HTTPS']) != 'off')) {
		return true;
	}
	if (!empty($options->trust_forwarded_headers) && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
		$proto = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
		if ($proto === 'https') {
			return true;
		}
	}
	return false;
}

// Adapted from WordPress
// http://core.trac.wordpress.org/browser/tags/3.5.1/wp-includes/formatting.php#L2173
function get_excerpt($text, $num_words=55, $more=null) {
	if (null === $more) $more = '…';
	$text = strip_tags($text);
	//TODO: Check if word count is based on single characters (East Asian characters)
	/*
	if (1==2) {
		$text = trim(preg_replace("/[\n\r\t ]+/", ' ', $text), ' ');
		preg_match_all('/./u', $text, $words_array);
		$words_array = array_slice($words_array[0], 0, $num_words + 1);
		$sep = '';
	} else {
		$words_array = preg_split("/[\n\r\t ]+/", $text, $num_words + 1, PREG_SPLIT_NO_EMPTY);
		$sep = ' ';
	}
	*/
	$words_array = preg_split("/[\n\r\t ]+/", $text, $num_words + 1, PREG_SPLIT_NO_EMPTY);
	$sep = ' ';
	if (count($words_array) > $num_words) {
		array_pop($words_array);
		$text = implode($sep, $words_array);
		$text = $text.$more;
	} else {
		$text = implode($sep, $words_array);
	}
	// trim whitespace at beginning or end of string
	// See: http://stackoverflow.com/questions/4166896/trim-unicode-whitespace-in-php-5-2
	$text = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', $text);
	return $text;
}

function url_allowed($url) {
	global $options;
	if (!empty($options->allowed_hosts)) {
		return HostList::urlMatches($url, (array)$options->allowed_hosts);
	}
	if (!empty($options->allowed_urls)) {
		$allowed = false;
		foreach ($options->allowed_urls as $allowurl) {
			if (stristr($url, $allowurl) !== false) {
				$allowed = true;
				break;
			}
		}
		if (!$allowed) return false;
	} else {
		foreach ($options->blocked_urls as $blockurl) {
			if (stristr($url, $blockurl) !== false) {
				return false;
			}
		}
	}
	return true;
}

//////////////////////////////////////////////
// Convert $html to UTF8
// (uses HTTP headers and HTML to find encoding)
// adapted from http://stackoverflow.com/questions/910793/php-detect-encoding-and-make-everything-utf-8
//////////////////////////////////////////////
function convert_to_utf8($html, $header=null) {
	$encoding = null;
	if ($html || $header) {
		if (is_array($header)) $header = implode("\n", $header);
		if (!$header || !preg_match_all('/^Content-Type:\s+([^;]+)(?:;\s*charset=["\']?([^;"\'\n]*))?/im', $header, $match, PREG_SET_ORDER)) {
			// error parsing the response
			debug('Could not find Content-Type header in HTTP response');
		} else {
			$match = end($match); // get last matched element (in case of redirects)
			if (isset($match[2])) $encoding = trim($match[2], "\"' \r\n\0\x0B\t");
		}
		// TODO: check to see if encoding is supported (can we convert it?)
		// If it's not, result will be empty string.
		// For now we'll check for invalid encoding types returned by some sites, e.g. 'none'
		// Problem URL: http://facta.co.jp/blog/archives/20111026001026.html
		if (!$encoding || $encoding == 'none') {
			// search for encoding in HTML - only look at the first 50000 characters
			// Why 50000? See, for example, http://www.lemonde.fr/festival-de-cannes/article/2012/05/23/deux-cretes-en-goguette-sur-la-croisette_1705732_766360.html
			// TODO: improve this so it looks at smaller chunks first
			$html_head = substr($html, 0, 50000);
			if (preg_match('/^<\?xml\s+version=(?:"[^"]*"|\'[^\']*\')\s+encoding=("[^"]*"|\'[^\']*\')/s', $html_head, $match)) {
				$encoding = trim($match[1], '"\'');
			} elseif (preg_match('/<meta\s+http-equiv=["\']?Content-Type["\']? content=["\'][^;]+;\s*charset=["\']?([^;"\'>]+)/i', $html_head, $match)) {
				$encoding = trim($match[1]);
			} elseif (preg_match_all('/<meta\s+([^>]+)>/i', $html_head, $match)) {
				foreach ($match[1] as $_test) {
					if (preg_match('/charset=["\']?([^"\']+)/i', $_test, $_m)) {
						$encoding = trim($_m[1]);
						break;
					}
				}
			}
		}
		if (isset($encoding)) $encoding = strtolower(trim($encoding));
		// fix bad encoding values
		if ($encoding === 'iso-8850-1') $encoding = 'iso-8859-1';
		if (!$encoding || ($encoding === 'iso-8859-1')) {
			// replace MS Word smart qutoes
			$trans = array();
			$trans[chr(130)] = '&sbquo;';    // Single Low-9 Quotation Mark
			$trans[chr(131)] = '&fnof;';    // Latin Small Letter F With Hook
			$trans[chr(132)] = '&bdquo;';    // Double Low-9 Quotation Mark
			$trans[chr(133)] = '&hellip;';    // Horizontal Ellipsis
			$trans[chr(134)] = '&dagger;';    // Dagger
			$trans[chr(135)] = '&Dagger;';    // Double Dagger
			$trans[chr(136)] = '&circ;';    // Modifier Letter Circumflex Accent
			$trans[chr(137)] = '&permil;';    // Per Mille Sign
			$trans[chr(138)] = '&Scaron;';    // Latin Capital Letter S With Caron
			$trans[chr(139)] = '&lsaquo;';    // Single Left-Pointing Angle Quotation Mark
			$trans[chr(140)] = '&OElig;';    // Latin Capital Ligature OE
			$trans[chr(145)] = '&lsquo;';    // Left Single Quotation Mark
			$trans[chr(146)] = '&rsquo;';    // Right Single Quotation Mark
			$trans[chr(147)] = '&ldquo;';    // Left Double Quotation Mark
			$trans[chr(148)] = '&rdquo;';    // Right Double Quotation Mark
			$trans[chr(149)] = '&bull;';    // Bullet
			$trans[chr(150)] = '&ndash;';    // En Dash
			$trans[chr(151)] = '&mdash;';    // Em Dash
			$trans[chr(152)] = '&tilde;';    // Small Tilde
			$trans[chr(153)] = '&trade;';    // Trade Mark Sign
			$trans[chr(154)] = '&scaron;';    // Latin Small Letter S With Caron
			$trans[chr(155)] = '&rsaquo;';    // Single Right-Pointing Angle Quotation Mark
			$trans[chr(156)] = '&oelig;';    // Latin Small Ligature OE
			$trans[chr(159)] = '&Yuml;';    // Latin Capital Letter Y With Diaeresis
			$html = strtr($html, $trans);
		}
		if (!$encoding) {
			debug('No character encoding found, so treating as UTF-8');
			$encoding = 'utf-8';
		} else {
			debug('Character encoding: '.$encoding);
			if ($encoding !== 'utf-8') {
				debug('Converting to UTF-8');
				$html = \SimplePie\Misc::change_encoding($html, $encoding, 'utf-8');
			}
		}
	}
	return $html;
}

function make_absolute($base, $elem) {
	$base = new \SimplePie\IRI($base);
	// remove '//' in URL path (used to prevent URLs from resolving properly)
	// TODO: check if this is still the case
	if (isset($base->path)) $base->path = preg_replace('!//+!', '/', $base->path);
	foreach(array('a'=>'href', 'img'=>'src') as $tag => $attr) {
		$elems = $elem->getElementsByTagName($tag);
		for ($i = $elems->length-1; $i >= 0; $i--) {
			$e = $elems->item($i);
			//$e->parentNode->replaceChild($articleContent->ownerDocument->createTextNode($e->textContent), $e);
			make_absolute_attr($base, $e, $attr);
		}
		if (strtolower($elem->tagName) == $tag) make_absolute_attr($base, $elem, $attr);
	}
	// srcset on <img> and <picture><source> (3.9.5: relative srcset URLs rewritten to absolute form)
	foreach (array('img', 'source') as $tag) {
		$elems = $elem->getElementsByTagName($tag);
		for ($i = $elems->length-1; $i >= 0; $i--) {
			make_absolute_srcset($base, $elems->item($i));
		}
		if (strtolower($elem->tagName) == $tag) make_absolute_srcset($base, $elem);
	}
}
// Rewrite relative URLs in an element's srcset (see Srcset::absolutize()); drop the attributes if nothing usable is left.
function make_absolute_srcset($base, $e) {
	if (!$e->hasAttribute('srcset')) return;
	$value = Srcset::absolutize($e->getAttribute('srcset'), $base);
	if ($value !== '') {
		$e->setAttribute('srcset', $value);
	} else {
		$e->removeAttribute('srcset');
		$e->removeAttribute('sizes');
	}
}
function make_absolute_attr($base, $e, $attr) {
	if ($e->hasAttribute($attr)) {
		// Trim leading and trailing white space. I don't really like this but 
		// unfortunately it does appear on some sites. e.g.  <img src=" /path/to/image.jpg" />
		$url = trim(str_replace('%20', ' ', $e->getAttribute($attr)));
		$url = str_replace(' ', '%20', $url);
		if (!preg_match('!^https?://!i', $url)) {
			if ($absolute = \SimplePie\IRI::absolutize($base, $url)) {
				$e->setAttribute($attr, $absolute->get_uri());
			}
		}
	}
}
function make_absolute_str($base, $url) {
	$base = new \SimplePie\IRI($base);
	// remove '//' in URL path (causes URLs not to resolve properly)
	if (isset($base->path)) $base->path = preg_replace('!//+!', '/', $base->path);
	if (preg_match('!^https?://!i', $url)) {
		// already absolute
		return $url;
	} else {
		if ($absolute = \SimplePie\IRI::absolutize($base, $url)) {
			return $absolute->get_uri();
		}
		return false;
	}
}
function ftr_sanitize_html_tag($element, $attributes = 0) {
	if ($attributes === 0) {
		return "</{$element}>";
	}
	static $empty = array('area'=>1, 'br'=>1, 'col'=>1, 'command'=>1, 'embed'=>1, 'hr'=>1, 'img'=>1, 'input'=>1, 'isindex'=>1, 'keygen'=>1, 'link'=>1, 'meta'=>1, 'param'=>1, 'source'=>1, 'track'=>1, 'wbr'=>1);
	if (is_array($attributes) && isset($attributes['srcset'])) {
		$decoded = html_entity_decode($attributes['srcset'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$clean = Srcset::sanitize($decoded);
		if ($clean !== '') {
			$attributes['srcset'] = htmlspecialchars($clean, ENT_QUOTES, 'UTF-8');
		} else {
			unset($attributes['srcset'], $attributes['sizes']);
		}
	}
	$attrStr = '';
	if (is_array($attributes)) {
		foreach ($attributes as $k => $v) {
			$attrStr .= " {$k}=\"{$v}\"";
		}
	}
	return "<{$element}{$attrStr}" . (isset($empty[$element]) ? ' /' : '') . '>';
}

function make_html($dom, $inner=false) {
	static $html5 = null;
	if ($html5 === null) {
		$html5 = new Masterminds\HTML5(array('disable_html_ns' => true));
	}
	if (!$inner) {
		return $html5->saveHTML($dom);
	}
	$_inner = '';
	if ($dom->hasChildNodes()) {
		foreach ($dom->childNodes as $child) {
			$_inner .= $html5->saveHTML($child);
		}
	}
	return $_inner;
}
// returns single page response, or false if not found
function get_single_page($item, $html, $url) {
	global $http, $extractor;
	debug('Looking for site config files to see if single page link exists');
	$site_config = $extractor->buildSiteConfig($url, $html);
	$splink = null;
	if (!empty($site_config->single_page_link)) {
		$splink = $site_config->single_page_link;
	} elseif (!empty($site_config->single_page_link_in_feed)) {
		// single page link xpath is targeted at feed
		$splink = $site_config->single_page_link_in_feed;
		// so let's replace HTML with feed item description
		$html = $item->get_description();
	}
	if (isset($splink)) {
		// Build DOM tree from HTML
		$readability = new Readability($html, $url);
		$xpath = new DOMXPath($readability->dom);
		// Loop through single_page_link xpath expressions
		$single_page_url = null;
		foreach ($splink as $pattern) {
			// Do we have conditions?
			$condition = $site_config->get_if_page_contains_condition('single_page_link', $pattern);
			if ($condition) {
				$elems = @$xpath->evaluate($condition, $readability->dom);
				if ($elems instanceof DOMNodeList && $elems->length > 0) {
					// all fine
				} else {
					// move on to next single page link XPath
					continue;
				}
			}
			$elems = @$xpath->evaluate($pattern, $readability->dom);
			if (is_string($elems)) {
				$single_page_url = trim($elems);
				break;
			} elseif ($elems instanceof DOMNodeList && $elems->length > 0) {
				foreach ($elems as $item) {
					if ($item instanceof DOMElement && $item->hasAttribute('href')) {
						$single_page_url = $item->getAttribute('href');
						break 2;
					} elseif ($item instanceof DOMAttr && $item->value) {
						$single_page_url = $item->value;
						break 2;
					}
				}
			}
		}
		$base_url = get_base_url($readability->dom, $url);
		if (!$base_url) $base_url = $url;
		// If we've got URL, resolve against $base_url
		if (isset($single_page_url) && ($single_page_url = make_absolute_str($base_url, $single_page_url))) {
			// check it's not what we have already and is permitted by allowed_hosts / blocked_urls
			if ($single_page_url != $url && url_allowed($single_page_url)) {
				// it's not, so let's try to fetch it...
				$_prev_ref = $http->referer;
				$http->referer = $single_page_url;
				if (($response = $http->get($single_page_url, true)) && $response['status_code'] < 300) {
					$http->referer = $_prev_ref;
					if (url_allowed($response['effective_url'])) {
						return $response;
					}
					debug('Single-page effective URL blocked by policy');
				}
				$http->referer = $_prev_ref;
			}
		}
	}
	return false;
}

// based on content-type http header, decide what to do
// param: HTTP headers string
// return: array with keys: 'mime', 'type', 'subtype', 'action', 'name'
// e.g. array('mime'=>'image/jpeg', 'type'=>'image', 'subtype'=>'jpeg', 'action'=>'link', 'name'=>'Image')
function get_mime_action_info($headers) {
	global $options;
	// check if action defined for returned Content-Type
	$info = array();
	if (preg_match_all('!^Content-Type:\s*(([-\w]+)/([-\w.+]+))!im', $headers, $matches, PREG_SET_ORDER)) {
		$match = end($matches);
		// look for full mime type (e.g. image/jpeg) or just type (e.g. image)
		// match[1] = full mime type, e.g. image/jpeg
		// match[2] = first part, e.g. image
		// match[3] = last part, e.g. jpeg
		$info['mime'] = strtolower(trim($match[1]));
		$info['type'] = strtolower(trim($match[2]));
		$info['subtype'] = strtolower(trim($match[3]));
		foreach (array($info['mime'], $info['type']) as $_mime) {
			if (isset($options->content_type_exc[$_mime])) {
				$info['action'] = $options->content_type_exc[$_mime]['action'];
				$info['name'] = $options->content_type_exc[$_mime]['name'];
				break;
			}
		}
	}
	return $info;
}

function remove_url_cruft($url) {
	$parts = explode('#', $url, 2);
	$base_and_query = explode('?', $parts[0], 2);
	if (count($base_and_query) < 2) return $url;
	$kept = array();
	foreach (explode('&', $base_and_query[1]) as $param) {
		if ($param === '' || preg_match('/^utm_[a-z]+=/i', $param)) continue;
		$kept[] = $param;
	}
	$out = $base_and_query[0] . (!empty($kept) ? '?' . implode('&', $kept) : '');
	if (isset($parts[1])) $out .= '#' . $parts[1];
	return $out;
}

function make_substitutions($string) {
	if ($string == '') return $string;
	global $item, $effective_url;
	$string = str_replace('{url}', htmlspecialchars($item->get_permalink()), $string);
	$string = str_replace('{effective-url}', htmlspecialchars((string)$effective_url), $string);
	return $string;
}

function get_cache() {
	global $options, $valid_key;
	static $cache = null;
	if ($cache === null) {
		$frontendOptions = array(
			'lifetime' => $options->cache_time*60, // cache lifetime
			'automatic_serialization' => false,
			'write_control' => false,
			'automatic_cleaning_factor' => $options->cache_cleanup,
			'ignore_user_abort' => false
		);
		$_cdir = ($valid_key) ? $options->cache_dir.'/rss-with-key/' : $options->cache_dir.'/rss/';
		if (!is_dir($_cdir)) {
			@mkdir($_cdir, 0750, true);
		}
		$backendOptions = array(
			'cache_dir' => $_cdir, // directory where to put the cache files
			'file_locking' => true,
			'read_control' => true,
			'read_control_type' => 'strlen',
			'hashed_directory_level' => $options->cache_directory_level,
			'hashed_directory_perm' => 0750,
			'cache_file_perm' => 0640,
			'file_name_prefix' => 'ff'
		);
		// getting a Zend_Cache_Core object
		$cache = Zend_Cache::factory('Core', 'File', $frontendOptions, $backendOptions);
	}
	return $cache;
}

function debug($msg) {
	global $debug_mode;
	if ($debug_mode) {
		echo '* ',$msg,"\n";
		if (ob_get_level() > 0) ob_flush();
		flush();
	}
}