<?php
/**
 * Humble HTTP Agent
 * 
 * This class fetches URLs in parallel with the curl_multi_* functions.
 *
 * @version 1.8
 * @date 2017-09-25
 * @author Keyvan Minoukadeh
 * @copyright 2011-2016 Keyvan Minoukadeh
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPL v3
 *
 * Changed in this fork:
 * - 2026-12-08: curl_multi is the only transport (the pecl_http and file_get_contents() paths cannot pin
 *   resolved addresses, and were removed with their helpers); one rolling window per batch; a wall-clock
 *   deadline and a low-speed limit for every transfer; gzip is requested and decoded within
 *   max_response_bytes; CR, LF and NUL are stripped from outbound header values; only the final response's
 *   headers are kept (no proxy CONNECT or 1xx blocks).
 * - 2026-12-10: redirect targets (Location headers and meta refresh) are resolved with Uri\WhatWg\Url, as a
 *   browser resolves them; an agent's transfers share one connection cache and TLS session cache (not DNS); and
 *   before each request is sent, a check stops it unless its connection, new or reused, is to a vetted address.
 */

require_once dirname(__FILE__).'/../SafeHttpUrl.php';

class HumbleHttpAgent
{
	const METHOD_REQUEST_POOL = 1;
	const METHOD_CURL_MULTI = 2;
	const METHOD_FILE_GET_CONTENTS = 4;
	// Upper bound for a single response body (bytes). Larger responses are aborted.
	const MAX_RESPONSE_BYTES = 10485760;
	const MAX_REDIRECTS = 5;
	//const UA_BROWSER = 'Mozilla/5.0 (Windows NT 6.1; WOW64; rv:2.0.1) Gecko/20100101 Firefox/4.0.1';
	// Desktop Chrome on Windows. Chrome freezes the minor/build parts of its UA string ("User-Agent reduction"),
	// so this form stays current without chasing patch releases. Sites can still override it with http_header: user-agent.
	const UA_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
	// Sent when fetching feeds (some feed hosts return HTML to browsers). Major.minor only.
	const UA_PHP = 'PHP/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
	const REF_GOOGLE = 'http://www.google.co.uk/url?sa=t&source=web&cd=1';
	
	protected $requests = array();
	protected $redirectQueue = array();
	protected $requestOptions;
	protected $maxParallelRequests = 5;
	protected $maxResponseBytes = self::MAX_RESPONSE_BYTES;
	protected $deadline = 0.0;
	protected $cache = null; //TODO
	protected $curlOptions;
	protected $minimiseMemoryUse = false; //TODO
	protected $cookieJar = array();
	protected $hostIpCache = array();
	protected $share;
	public $debug = false;
	public $debugVerbose = false;
	public $rewriteHashbangFragment = true; // see http://code.google.com/web/ajaxcrawling/docs/specification.html
	public $siteConfigBuilder = null; // can be set to an instance of ContentExtractor to have site config files used for custom HTTP headers
	public $maxRedirects = 5;
	public $userAgentMap = array();
	public $rewriteUrls = array();
	public $userAgentDefault;
	public $referer;
	//public $userAgent = 'Mozilla/5.0';
	
	// Prevent certain file/mime types
	// HTTP responses which match these content types will
	// be returned without body.
	public $headerOnlyTypes = array();
	// URLs ending with one of these extensions will
	// prompt Humble HTTP Agent to send a HEAD request first
	// to see if returned content type matches $headerOnlyTypes.
	public $headerOnlyClues = array('pdf','mp3','zip','exe','gif','gzip','gz','jpeg','jpg','mpg','mpeg','png','ppt','mov');
	// AJAX triggers to search for.
	// for AJAX sites, e.g. Blogger with its dynamic views templates.
	public $ajaxTriggers = array("<meta name='fragment' content='!'",'<meta name="fragment" content="!"',"<meta content='!' name='fragment'",'<meta content="!" name="fragment"');
	
	//TODO: set max file size
	//TODO: normalise headers
	
	function __construct($requestOptions=null, $method=null) {
		$this->userAgentDefault = self::UA_BROWSER;
		$this->referer = self::REF_GOOGLE;
		// Only METHOD_CURL_MULTI is allowed because legacy transports (pecl_http RequestPool
		// and file_get_contents) cannot pin resolved IPs via CURLOPT_RESOLVE against DNS rebinding.
		if ($method !== null && $method !== self::METHOD_CURL_MULTI) {
			throw new \InvalidArgumentException(
				'Unsupported HTTP transport method; only HumbleHttpAgent::METHOD_CURL_MULTI is supported.'
			);
		}
		if (!function_exists('curl_multi_init')) {
			throw new \RuntimeException('cURL multi support is required for HumbleHttpAgent::METHOD_CURL_MULTI.');
		}
		require_once(dirname(__FILE__).'/RollingCurl.php');

		$this->requestOptions = array(
			'timeout' => 15,
			'low_speed_limit' => 1024,
			'low_speed_time' => 10,
			'deadline' => 0.0,
		);
		if (is_array($requestOptions)) {
			$this->requestOptions = array_merge($this->requestOptions, $requestOptions);
		}
		if (isset($this->requestOptions['max_response_bytes'])) {
			$this->maxResponseBytes = max(1024, (int)$this->requestOptions['max_response_bytes']);
		}
		$this->deadline = max(0.0, (float)$this->requestOptions['deadline']);
		if (isset($this->requestOptions['max_redirects'])) {
			$this->maxRedirects = max(0, min(10, (int)$this->requestOptions['max_redirects']));
		} else {
			$this->maxRedirects = self::MAX_REDIRECTS;
		}
		if (isset($this->requestOptions['max_parallel_requests'])) {
			$this->setMaxParallelRequests($this->requestOptions['max_parallel_requests']);
		}

		$maxBytes = $this->maxResponseBytes;
		$timeout = max(1, (int)$this->requestOptions['timeout']);
		$lowSpeedLimit = max(0, (int)$this->requestOptions['low_speed_limit']);
		$lowSpeedTime = max(0, (int)$this->requestOptions['low_speed_time']);
		$this->curlOptions = array(
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
			CURLOPT_TIMEOUT => $timeout,
			// Always verify TLS certificates (was disabled upstream).
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			// Only plain HTTP(S); never file://, gopher://, etc. on redirect or initial request.
			CURLOPT_PROTOCOLS_STR => 'http,https',
			CURLOPT_REDIR_PROTOCOLS_STR => 'http,https',
			// Abort the transfer when the body outgrows the cap or the request's wall-clock deadline passes.
			CURLOPT_NOPROGRESS => false,
			CURLOPT_PROGRESSFUNCTION => function ($resource, $dlTotal, $dlNow) use ($maxBytes) {
				return ($dlNow > $maxBytes || $this->isDeadlineExceeded()) ? 1 : 0;
			},
		);
		if ($lowSpeedLimit > 0 && $lowSpeedTime > 0) {
			$this->curlOptions[CURLOPT_LOW_SPEED_LIMIT] = $lowSpeedLimit;
			$this->curlOptions[CURLOPT_LOW_SPEED_TIME] = $lowSpeedTime;
		}
		// Use proxy? Note: SafeHttpUrl::resolve() still validates scheme, port, and local DNS
		// answers on every hop so proxy configuration never bypasses SSRF checks, but an HTTP
		// proxy performs its own upstream DNS resolution and must enforce egress filtering itself.
		if (isset($this->requestOptions['proxyhost']) && $this->requestOptions['proxyhost']) {
			$this->curlOptions[CURLOPT_PROXY] = $this->requestOptions['proxyhost'];
			if (isset($this->requestOptions['proxyauth'])) {
				$this->curlOptions[CURLOPT_PROXYUSERPWD] = $this->requestOptions['proxyauth'];
			}
		}
		// One connection cache and TLS session cache for all of this agent's transfers (the feed, its items,
		// redirects, single-page and multipage fetches), so that requests to a host reuse its connection. The DNS
		// cache is not shared: each transfer is pinned to its own vetted addresses (CURLOPT_RESOLVE), and a reused
		// connection is checked against them too (pinnedAddressCheck()).
		$this->share = curl_share_init();
		curl_share_setopt($this->share, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT);
		curl_share_setopt($this->share, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
		$this->curlOptions[CURLOPT_SHARE] = $this->share;
	}
	
	protected function debug($msg) {
		if ($this->debug) {
			$mem = round(memory_get_usage()/1024, 2);
			$memPeak = round(memory_get_peak_usage()/1024, 2);
			echo '* ',$msg;
			if ($this->debugVerbose) echo ' - mem used: ',$mem," (peak: $memPeak)";
			echo "\n";
			if (ob_get_level() > 0) ob_flush();
			flush();
		}
	}
	
	protected function getUserAgent($url, $asArray=false) {
		$host = @parse_url($url, PHP_URL_HOST);
		if (is_string($host) && strtolower(substr($host, 0, 4)) == 'www.') {
			$host = substr($host, 4);
		}
		if ($host) {
			$try = array($host);
			$split = explode('.', $host);
			if (count($split) > 1) {
				array_shift($split);
				$try[] = '.'.implode('.', $split);
			}
			foreach ($try as $h) {
				if (isset($this->userAgentMap[$h])) {
					$ua = $this->userAgentMap[$h];
					break;
				}
			}
		}
		if (!isset($ua)) $ua = $this->userAgentDefault;
		if ($asArray) {
			return array('User-Agent' => $ua);
		} else {
			return 'User-Agent: '.$ua;
		}
	}
	
	public function rewriteHashbangFragment($url) {
		// return $url if there's no '#!'
		if (strpos($url, '#!') === false) return $url;
		// split $url and rewrite
		$iri = new \SimplePie\IRI($url);
		$fragment = substr($iri->fragment, 1); // strip '!'
		$iri->fragment = null;
		if (isset($iri->query)) {
			parse_str($iri->query, $query);
		} else {
			$query = array();
		}
		$query['_escaped_fragment_'] = (string)$fragment;
		$iri->query = str_replace('%2F', '/', http_build_query($query)); // needed for some sites
		return $iri->get_iri();
	}
	
	public function getRedirectURLfromHTML($url, $html) {
		$redirect_url = $this->getMetaRefreshURL($url, $html);
		if (!$redirect_url) {
			$redirect_url = $this->getUglyURL($url, $html);
		}
		return $redirect_url;
	}
	
	/**
	 * Find the target of a <meta http-equiv="refresh"> redirect in the first 128 KiB of $html.
	 * Handles any attribute order, quoting style and delay, "url=" in any case, and ignores
	 * HTML comments (e.g. IE conditional comments). A refresh without a URL (reload the same
	 * page) is not a redirect. Returns the raw (entity-encoded) URL, or false.
	 */
	public static function parseMetaRefresh($html) {
		$html = (string)substr((string)$html, 0, 131072);
		$stripped = preg_replace('/<!--.*?-->/s', '', $html);
		if ($stripped !== null) $html = $stripped;
		if (!preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) return false;
		foreach ($tags[0] as $tag) {
			if (!preg_match('/\bhttp-equiv\s*=\s*(["\']?)\s*refresh\s*\1(?=[\s\/>]|$)/i', $tag)) continue;
			if (!preg_match('/\bcontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $c)) continue;
			$content = $c[1] !== '' ? $c[1] : (isset($c[2]) && $c[2] !== '' ? $c[2] : (isset($c[3]) ? $c[3] : ''));
			if (preg_match('/^\s*\d+(?:\.\d*)?\s*[;,]\s*(?:url\s*=\s*)?(["\']?)(.+?)\1\s*$/is', $content, $m) && trim($m[2]) !== '') {
				return trim($m[2]);
			}
		}
		return false;
	}

	public function getMetaRefreshURL($url, $html) {
		if ($html == '') return false;

		// TODO: parse HTML properly
		// For now, to deal with cases where meta refresh matches but shouldn't, e.g. CNN's 
		// <!--[if lte IE 9]><meta http-equiv="refresh" content="1;url=/2.37.2/static/unsupp.html" /><![endif]-->
		// we do the string replacements in the site config file before looking for the meta refresh
		if (isset($this->siteConfigBuilder)) {
			$sconfig = $this->siteConfigBuilder->buildSiteConfig($url);
			// do string replacements
			if (!empty($sconfig->find_string)) {
				if (count($sconfig->find_string) == count($sconfig->replace_string)) {
					$html = str_replace($sconfig->find_string, $sconfig->replace_string, $html, $_count);
					//$this->debug("Strings replaced: $_count (find_string and/or replace_string)");
				} else {
					//$this->debug('Skipped string replacement - incorrect number of find-replace strings in site config');
				}
			}
		}

		// <meta HTTP-EQUIV="REFRESH" content="0; url=http://www.bernama.com/bernama/v6/newsindex.php?id=943513">
		$redirect_url = self::parseMetaRefresh($html);
		if ($redirect_url === false) {
			return false;
		}
		$redirect_url = htmlspecialchars_decode($redirect_url); // For Facebook!
		$base = \Uri\WhatWg\Url::parse((string)$url);
		// remove '//' in URL path (causes URLs not to resolve properly)
		if ($base !== null && str_contains($base->getPath(), '//')) {
			$base = $base->withPath(preg_replace('!//+!', '/', $base->getPath()));
		}
		$absolute = self::resolveUrl($redirect_url, $base);
		if ($absolute !== false) {
			$this->debug('Meta refresh redirect found (http-equiv="refresh"), new URL: '.$absolute);
		}
		return $absolute;
	}

	/** $url resolved against $base (a string or Uri\WhatWg\Url) as a browser resolves it, or false. */
	public static function resolveUrl($url, $base) {
		if (!($base instanceof \Uri\WhatWg\Url)) $base = \Uri\WhatWg\Url::parse((string)$base);
		$absolute = ($base === null) ? null : \Uri\WhatWg\Url::parse((string)$url, $base);
		return ($absolute === null) ? false : $absolute->toAsciiString();
	}

	/**
	 * A CURLOPT_PREREQFUNCTION callback that lets a request be sent only on a connection to one of $ips (in any
	 * notation). libcurl calls it once the connection is made, or taken from the connection cache, before it
	 * sends the request; the transfer then fails with CURLE_ABORTED_BY_CALLBACK.
	 */
	public static function pinnedAddressCheck(array $ips) {
		$allowed = array();
		foreach ($ips as $ip) {
			$packed = inet_pton((string)$ip);
			if ($packed !== false) $allowed[$packed] = true;
		}
		return static function ($ch, $primaryIp) use ($allowed) {
			$packed = inet_pton((string)$primaryIp);
			return ($packed !== false && isset($allowed[$packed])) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
		};
	}
	
	public function getUglyURL($url, $html) {
		if ($html == '') return false;
		$found = false;
		foreach ($this->ajaxTriggers as $string) {
			if (stripos($html, $string)) {
				$found = true;
				break;
			}
		}
		if (!$found) return false;
		$iri = new \SimplePie\IRI($url);
		if (isset($iri->query)) {
			parse_str($iri->query, $query);
		} else {
			$query = array();
		}
		$query['_escaped_fragment_'] = '';
		$iri->query = str_replace('%2F', '/', http_build_query($query)); // needed for some sites
		$ugly_url = $iri->get_iri();
		$this->debug('AJAX trigger (meta name="fragment" content="!") found, new URL: '.$ugly_url);
		return $ugly_url;
	}
	
	public function removeFragment($url) {
		$pos = strpos($url, '#');
		if ($pos === false) {
			return $url;
		} else {
			return substr($url, 0, $pos);
		}
	}
	
	public function convertIdn($url) {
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
		return $url;
	}

	public function rewriteUrls($url) {
		foreach ($this->rewriteUrls as $find => $action) {
			if (strpos($url, $find) !== false) {
				if (is_array($action)) {
					return strtr($url, $action);
				}
			}
		}
		return $url;
	}
	
	public function enableDebug($bool=true) {
		$this->debug = (bool)$bool;
	}
	
	public function minimiseMemoryUse($bool = true) {
		$this->minimiseMemoryUse = $bool;
	}
	
	public function setMaxParallelRequests($max) {
		$this->maxParallelRequests = max(1, min(20, (int)$max));
	}
	
	public function validateUrl($url) {
		$url = filter_var($url, FILTER_SANITIZE_URL);
		$test = filter_var($url, FILTER_VALIDATE_URL);
		// deal with bug http://bugs.php.net/51192 (present in PHP 5.2.13 and PHP 5.3.2)
		if ($test === false) {
			$test = filter_var(strtr($url, '-', '_'), FILTER_VALIDATE_URL);
		}
		if ($test !== false && $test !== null && preg_match('!^https?://!i', $url)) {
			// SSRF guard: every outbound request (including each redirect hop) must target a public address
			if (SafeHttpUrl::resolve($url, $this->hostIpCache) === false) {
				$this->debug('Blocked URL (scheme, port, or non-public address): '.$url);
				return false;
			}
			return $url;
		} else {
			return false;
		}
	}
	
	public function isDeadlineExceeded() {
		return ($this->deadline > 0.0 && microtime(true) >= $this->deadline);
	}

	/** Drop the response to $url kept in memory, so that get() requests it again. */
	public function forget($url) {
		unset($this->requests["$url"]);
	}

	public function fetchAll(array $urls) {
		// Every entry point (feed items, next/single page links, redirects) funnels through here,
		// so the SSRF check cannot be skipped by a caller. validateUrl() resolves host names, which
		// can be slow, so URLs left when the wall-clock deadline passes are dropped unresolved.
		$urls = array_filter($urls, function ($u) { return !$this->isDeadlineExceeded() && $this->validateUrl($u) !== false; });
		$this->fetchAllOnce($urls, $isRedirect=false);
		$redirects = 0;
		while (!empty($this->redirectQueue) && ++$redirects <= $this->maxRedirects && !$this->isDeadlineExceeded()) {
			$this->debug("Following redirects #$redirects...");
			$this->fetchAllOnce($this->redirectQueue, $isRedirect=true);
		}
		$this->redirectQueue = array();
		$this->deleteCookies();
	}
	
	// fetch all URLs without following redirects
	public function fetchAllOnce(array $urls, $isRedirect=false) {
		if (!$isRedirect) $urls = array_unique($urls);
		if (empty($urls)) return;

		$this->debug('Starting parallel fetch (curl_multi_*, rolling window '.$this->maxParallelRequests.' for '.count($urls).' URLs)');
		$pool = new RollingCurl(array($this, 'handleCurlResponse'));
		$pool->window_size = $this->maxParallelRequests;
		$dispatched = array();

		foreach ($urls as $orig => $url) {
			if (!$isRedirect) $orig = $url;
			unset($this->redirectQueue[$orig]);
			$this->debug("...$url");
			if (!$isRedirect && isset($this->requests[$url])) {
				$this->debug("......in memory");
				continue;
			}
			$this->debug("......adding to pool");
			$req_url = $this->rewriteUrls($url);
			$req_url = $this->convertIdn($req_url);
			$req_url = ($this->rewriteHashbangFragment) ? $this->rewriteHashbangFragment($req_url) : $req_url;
			$req_url = $this->removeFragment($req_url);
			if (!empty($this->headerOnlyTypes) && !isset($this->requests[$orig]['wrongGuess']) && $this->possibleUnsupportedType($req_url)) {
				$_meth = 'HEAD';
			} else {
				$_meth = 'GET';
				unset($this->requests[$orig]['wrongGuess']);
			}

			// Site config http_header(...) lines override the defaults. gzip is decoded in get(), within
			// maxResponseBytes. CR, LF and NUL are stripped so that no value can add a header of its own.
			$scHeaders = array();
			if (isset($this->siteConfigBuilder)) {
				$scHeaders = $this->siteConfigBuilder->buildSiteConfig($req_url)->http_header;
			}
			$headerValues = array(
				'Cookie' => $scHeaders['cookie'] ?? $this->getCookies($orig, $req_url),
				'User-Agent' => $scHeaders['user-agent'] ?? $this->getUserAgent($req_url, true)['User-Agent'],
				'Referer' => $scHeaders['referer'] ?? $this->referer, // for picky sites
				'Accept-Encoding' => $scHeaders['accept-encoding'] ?? 'gzip',
			);
			$headers = array();
			foreach ($headerValues as $name => $value) {
				$value = str_replace(array("\r", "\n", "\0"), '', (string)$value);
				if ($value !== '') {
					$this->debug("......$name: $value");
					$headers[] = "$name: $value";
				}
			}

			$target = SafeHttpUrl::resolve($req_url, $this->hostIpCache);
			if ($target === false) {
				$this->debug('Blocked request at connect time: '.$req_url);
				continue;
			}
			$reqCurlOptions = $this->curlOptions;
			if ($this->deadline > 0.0) {
				// No transfer may start after, or outlast, the request's wall-clock deadline.
				$remaining = $this->deadline - microtime(true);
				if ($remaining <= 0.0) {
					$this->debug('Request wall-clock deadline exceeded; not queuing the rest of the batch');
					break;
				}
				$secondsLeft = max(1, (int)ceil($remaining));
				$reqCurlOptions[CURLOPT_TIMEOUT] = min($reqCurlOptions[CURLOPT_TIMEOUT], $secondsLeft);
				$reqCurlOptions[CURLOPT_CONNECTTIMEOUT] = min($reqCurlOptions[CURLOPT_CONNECTTIMEOUT], $secondsLeft);
			}
			// Pin the connection to all validated addresses (defeats DNS rebinding, keeps dual-stack fallback), and
			// check before the request is sent that its connection, new or reused, is to one of them. Through a
			// proxy, the connection is to the proxy.
			$reqCurlOptions[CURLOPT_RESOLVE] = array(SafeHttpUrl::formatResolveEntry($target));
			if (!isset($reqCurlOptions[CURLOPT_PROXY])) {
				$reqCurlOptions[CURLOPT_PREREQFUNCTION] = self::pinnedAddressCheck($target['ips']);
			}
			$httpRequest = new RollingCurlRequest($req_url, $_meth, null, $headers, $reqCurlOptions);
			$httpRequest->set_original_url($orig);
			$this->requests[$orig] = array('headers'=>null, 'body'=>null);
			$pool->add($httpRequest);
			$dispatched[$orig] = $url;
		}

		// did we get anything into the pool?
		if (count($pool) > 0) {
			$this->debug('Sending request...');
			$pool->execute(); // this will call handleCurlResponse() and populate $this->requests[$orig]
			$this->debug('Received responses');
			foreach ($dispatched as $orig => $url) {
				if (!isset($this->requests[$orig]['status_code'])) continue;
				if ($this->headerOnlyType($this->requests[$orig]['headers'])) {
					$this->requests[$orig]['body'] = '';
					$_header_only_type = true;
					$this->debug('Header only type returned');
				} else {
					$_header_only_type = false;
				}
				$status_code = $this->requests[$orig]['status_code'];
				if ((in_array($status_code, array(300, 301, 302, 303, 307)) || ($status_code > 307 && $status_code < 400)) && isset($this->requests[$orig]['location'])) {
					$base_for_redir = !empty($this->requests[$orig]['effective_url']) ? $this->requests[$orig]['effective_url'] : $url;
					// As a browser resolves it: \\host\path, for example, is another host, which validateUrl() then checks.
					$redirectURL = self::resolveUrl($this->requests[$orig]['location'], $base_for_redir);
					if ($redirectURL !== false && $this->validateUrl($redirectURL)) {
						$this->debug('Redirect detected. Valid URL: '.$redirectURL);
						$this->storeCookies($orig, $base_for_redir);
						$this->redirectQueue[$orig] = $redirectURL;
					} else {
						$this->debug('Redirect detected. Invalid URL: '.$this->requests[$orig]['location']);
					}
				} elseif (!$_header_only_type && $this->requests[$orig]['method'] == 'HEAD') {
					// the response content-type did not match our 'header only' types,
					// but we'd issued a HEAD request because we assumed it would. So
					// let's queue a proper GET request for this item...
					$this->debug('Wrong guess at content-type, queing GET request');
					$this->requests[$orig]['wrongGuess'] = true;
					$this->redirectQueue[$orig] = $this->requests[$orig]['effective_url'];
				} elseif (strpos($this->requests[$orig]['effective_url'], '_escaped_fragment_') === false) {
					// check for <meta http-equiv="refresh"> and <meta name='fragment' content='!'/>
					$html = (string)$this->requests[$orig]['body'];
					if ($html !== '' && self::isGzipped($this->requests[$orig]['headers'])) {
						$decoded = $this->gunzip($html);
						$html = ($decoded === false) ? '' : $decoded;
					}
					if ($html !== '') {
						$redirectURL = $this->getRedirectURLfromHTML($this->requests[$orig]['effective_url'], substr($html, 0, 150000));
						if ($redirectURL && $this->validateUrl($redirectURL)) {
							$this->redirectQueue[$orig] = $redirectURL;
						}
					}
				}
				unset($this->requests[$orig]['method']);
			}
		}
	}
	
	public function handleCurlResponse($response, $info, $request) {
		$orig = $request->url_original;
		$maxBytes = $this->maxResponseBytes;
		$headerSize = (int)($info['header_size'] ?? 0);
		$bodyLen = is_string($response) ? max(0, strlen($response) - $headerSize) : 0;
		if (!empty($info['curl_errno']) || $response === false || ($info['size_download'] ?? 0) > $maxBytes || $bodyLen > $maxBytes) {
			// Transfer failed or was aborted by the size/time cap: treat as a failed fetch, not a valid page.
			$this->debug('Transfer failed or exceeded '.$maxBytes.' bytes, aborted: '.$request->url_original);
			$this->requests[$orig]['headers'] = '';
			$this->requests[$orig]['body'] = null;
			$this->requests[$orig]['method'] = $request->method;
			$this->requests[$orig]['effective_url'] = $info['url'] ?? $orig;
			$this->requests[$orig]['status_code'] = 0;
			return;
		}
		// Keep only the final response's header block: curl also returns a proxy's CONNECT response and any
		// 1xx interim responses, which header parsers, CookieJar and SimplePie must not see.
		$headerBlocks = preg_split('/\r?\n\r?\n(?=HTTP\/)/i', substr($response, 0, $headerSize));
		$this->requests[$orig]['headers'] = end($headerBlocks);
		$this->requests[$orig]['body'] = substr($response, $headerSize);
		$this->requests[$orig]['method'] = $request->method;
		$this->requests[$orig]['effective_url'] = $info['url'];
		$this->requests[$orig]['status_code'] = (int)$info['http_code'];
		if (preg_match('/^Location:(.*?)$/mi', $this->requests[$orig]['headers'], $match)) {
			$this->requests[$orig]['location'] =  trim($match[1]);
		}
	}
	
	public function get($url, $remove=false, $gzdecode=true) {
		$url = "$url";
		if (isset($this->requests[$url]) && isset($this->requests[$url]['body'])) {
			$this->debug("URL already fetched - in memory ($url, effective: {$this->requests[$url]['effective_url']})");
			$response = $this->requests[$url];
		/*
		} elseif ($this->isCached($url)) {
			$this->debug("URL already fetched - in disk cache ($url)");
			$response = $this->getCached($url);
			$this->requests[$url] = $response;
		*/
		} else {
			$this->debug("Fetching URL ($url)");
			$this->fetchAll(array($url));
			if (isset($this->requests[$url]) && isset($this->requests[$url]['body'])) {
				$response = $this->requests[$url];
			} else {
				$this->debug("Request failed");
				$response = false;
			}
		}
		/*
		if ($this->minimiseMemoryUse && $response) {
			$this->cache($url);
			unset($this->requests[$url]);
		}
		*/
		if ($remove && $response) unset($this->requests[$url]);
		$maxBytes = $this->maxResponseBytes;
		if ($response && isset($response['body']) && strlen($response['body']) > $maxBytes) {
			$this->debug("Response body exceeds maxResponseBytes ($maxBytes)");
			unset($this->requests[$url]);
			return false;
		}
		if ($gzdecode && $response && isset($response['headers']) && self::isGzipped($response['headers'])) {
			if ($response['body'] !== '') {
				$decoded = $this->gunzip($response['body']);
				if ($decoded === false) {
					$this->debug('Failed to gunzip response body or decompressed size exceeded limit');
					unset($this->requests[$url]);
					return false;
				}
				$response['body'] = $decoded;
			}
			$response['headers'] = preg_replace('/^Content-Encoding:\s*(?:gzip|x-gzip)[^\r\n]*\r?\n?/im', '', $response['headers']);
			if (!$remove && isset($this->requests[$url])) {
				$this->requests[$url] = $response;
			}
		}
		return $response;
	}
	
	public function parallelSupport() {
		return function_exists('curl_multi_init');
	}

	private static function isGzipped($headers) {
		return preg_match('/^Content-Encoding:\s*(?:gzip|x-gzip)\b/im', $headers) === 1;
	}

	/** The decoded body, or false if it is not gzip or decodes to more than maxResponseBytes. */
	private function gunzip($body) {
		$decoded = @gzdecode($body, $this->maxResponseBytes);
		return ($decoded === false || strlen($decoded) > $this->maxResponseBytes) ? false : $decoded;
	}

	private function headerOnlyType($headers) {
		if (preg_match('!^Content-Type:\s*(([a-z-]+)/([^;\r\n ]+))!im', $headers, $match)) {
			// look for full mime type (e.g. image/jpeg) or just type (e.g. image)
			$match[1] = strtolower(trim($match[1]));
			$match[2] = strtolower(trim($match[2]));
			foreach (array($match[1], $match[2]) as $mime) {
				if (in_array($mime, $this->headerOnlyTypes)) return true;
			}
		}
		return false;
	}
	
	private function possibleUnsupportedType($url) {
		$path = @parse_url($url, PHP_URL_PATH);
		if ($path && strpos($path, '.') !== false) {
			$ext = strtolower(trim(pathinfo($path, PATHINFO_EXTENSION)));
			return in_array($ext, $this->headerOnlyClues);
		}
		return false;
	}

	protected function getCookies($orig, $req_url) {
		if (!isset($this->cookieJar[$orig])) return null;
		$jar = $this->cookieJar[$orig];
		if (!isset($jar)) {
			return null;
		}
		return $jar->getMatchingCookies($req_url);
	}

	protected function storeCookies($orig, $url) {
		$headers = $this->requests[$orig]['headers'];
		$cookies = CookieJar::extractCookies($headers);
		if (empty($cookies)) {
			return;
		}
		if (!isset($this->cookieJar[$orig])) {
			$this->cookieJar[$orig] = new CookieJar();
		}
		$this->cookieJar[$orig]->storeCookies($url, $cookies);
	}

	protected function deleteCookies() {
		$this->cookieJar = array();
	}

}

// gzdecode from http://www.php.net/manual/en/function.gzdecode.php#82930
if (!function_exists('gzdecode')) {
	function gzdecode($data,&$filename='',&$error='',$maxlength=null) 
	{
		$len = strlen($data);
		if ($len < 18 || strcmp(substr($data,0,2),"\x1f\x8b")) {
			$error = "Not in GZIP format.";
			return null;  // Not GZIP format (See RFC 1952)
		}
		$method = ord(substr($data,2,1));  // Compression method
		$flags  = ord(substr($data,3,1));  // Flags
		if ($flags & 31 != $flags) {
			$error = "Reserved bits not allowed.";
			return null;
		}
		// NOTE: $mtime may be negative (PHP integer limitations)
		$mtime = unpack("V", substr($data,4,4));
		$mtime = $mtime[1];
		$xfl   = substr($data,8,1);
		$os    = substr($data,8,1);
		$headerlen = 10;
		$extralen  = 0;
		$extra     = "";
		if ($flags & 4) {
			// 2-byte length prefixed EXTRA data in header
			if ($len - $headerlen - 2 < 8) {
				return false;  // invalid
			}
			$extralen = unpack("v",substr($data,8,2));
			$extralen = $extralen[1];
			if ($len - $headerlen - 2 - $extralen < 8) {
				return false;  // invalid
			}
			$extra = substr($data,10,$extralen);
			$headerlen += 2 + $extralen;
		}
		$filenamelen = 0;
		$filename = "";
		if ($flags & 8) {
			// C-style string
			if ($len - $headerlen - 1 < 8) {
				return false; // invalid
			}
			$filenamelen = strpos(substr($data,$headerlen),chr(0));
			if ($filenamelen === false || $len - $headerlen - $filenamelen - 1 < 8) {
				return false; // invalid
			}
			$filename = substr($data,$headerlen,$filenamelen);
			$headerlen += $filenamelen + 1;
		}
		$commentlen = 0;
		$comment = "";
		if ($flags & 16) {
			// C-style string COMMENT data in header
			if ($len - $headerlen - 1 < 8) {
				return false;    // invalid
			}
			$commentlen = strpos(substr($data,$headerlen),chr(0));
			if ($commentlen === false || $len - $headerlen - $commentlen - 1 < 8) {
				return false;    // Invalid header format
			}
			$comment = substr($data,$headerlen,$commentlen);
			$headerlen += $commentlen + 1;
		}
		$headercrc = "";
		if ($flags & 2) {
			// 2-bytes (lowest order) of CRC32 on header present
			if ($len - $headerlen - 2 < 8) {
				return false;    // invalid
			}
			$calccrc = crc32(substr($data,0,$headerlen)) & 0xffff;
			$headercrc = unpack("v", substr($data,$headerlen,2));
			$headercrc = $headercrc[1];
			if ($headercrc != $calccrc) {
				$error = "Header checksum failed.";
				return false;    // Bad header CRC
			}
			$headerlen += 2;
		}
		// GZIP FOOTER
		$datacrc = unpack("V",substr($data,-8,4));
		$datacrc = sprintf('%u',$datacrc[1] & 0xFFFFFFFF);
		$isize = unpack("V",substr($data,-4));
		$isize = $isize[1];
		// decompression:
		$bodylen = $len-$headerlen-8;
		if ($bodylen < 1) {
			// IMPLEMENTATION BUG!
			return null;
		}
		$body = substr($data,$headerlen,$bodylen);
		$data = "";
		if ($bodylen > 0) {
			switch ($method) {
			case 8:
				// Currently the only supported compression method:
				$data = gzinflate($body,$maxlength);
				break;
			default:
				$error = "Unknown compression method.";
				return false;
			}
		}  // zero-byte body content is allowed
		// Verifiy CRC32
		$crc   = sprintf("%u",crc32($data));
		$crcOK = $crc == $datacrc;
		$lenOK = $isize == strlen($data);
		if (!$lenOK || !$crcOK) {
			$error = ( $lenOK ? '' : 'Length check FAILED. ') . ( $crcOK ? '' : 'Checksum FAILED.');
			return false;
		}
		return $data;
	}
}