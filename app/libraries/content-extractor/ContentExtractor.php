<?php
/**
 * Content Extractor
 * 
 * Uses patterns specified in site config files and auto detection (hNews/PHP Readability) 
 * to extract content from HTML files.
 * 
 * @version 1.4
 * @date 2017-09-25
 * @author Keyvan Minoukadeh
 * @copyright 2017 Keyvan Minoukadeh
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPL v3
 */

class ContentExtractor
{
	/** The Open Graph properties and Twitter Card names read from <head> (the first of each). */
	const OPENGRAPH = array('og:title'=>1, 'og:type'=>1, 'og:url'=>1, 'og:image'=>1, 'og:description'=>1);
	// TODO: add more Twitter Card elements, but multiple colons, e.g. twitter:site:id cause problems for RSS validation (namespace). For the others, maybe only return in JSON output
	const TWITTER_CARD = array('twitter:card'=>1, 'twitter:site'=>1, 'twitter:creator'=>1, 'twitter:description'=>1, 'twitter:title'=>1, 'twitter:image'=>1);
	protected $html;
	protected $config;
	protected $userSubmittedConfig;
	protected $title;
	protected $nativeAd = false;
	protected $author = array();
	protected $language;
	protected $date;
	protected $body;
	protected $success = false;
	protected $nextPageUrl;
	protected $opengraph = array();
	protected $twitterCard = array();
	public $allowedParsers = array('libxml', 'html5php');
	public $defaultParser = 'libxml';
	public $parserOverride = null;
	public $fingerprints = array();
	public $stripImages = false;
	public $readability;
	private $parsed = null; // array($html, $parser, Readability) from parse()
	public $debug = false;
	public $debugVerbose = false;

	function __construct($path, $fallback=null) {
		SiteConfig::set_config_path($path, $fallback);	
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
	
	public function reset() {
		// we do not reset $this->userSubmittedConfig (it gets reused)
		$this->html = null;
		$this->readability = null;
		$this->config = null;
		$this->title = null;
		$this->nativeAd = false;
		$this->body = null;
		$this->author = array();
		$this->language = null;
		$this->date = null;
		$this->nextPageUrl = null;
		$this->success = false;
		$this->opengraph = array();
		$this->twitterCard = array();
	}

	public function findHostUsingFingerprints($html) {
		$this->debug('Checking fingerprints...');
		$head = substr($html, 0, 8000);
		foreach ($this->fingerprints as $_fp => $_fphost) {
			$lookin = 'html';
			if (is_array($_fphost)) {
				if (isset($_fphost['head']) && $_fphost['head']) {
					$lookin = 'head';
				}
				$_fphost = $_fphost['hostname'];
			}
			if (strpos($$lookin, $_fp) !== false) {
				$this->debug("Found match: $_fphost");
				return $_fphost;
			}
		}
		$this->debug('No fingerprint matches');
		return false;
	}
	
	// returns SiteConfig instance (joined in order: exact match, wildcard, fingerprint, global, default)
	public function buildSiteConfig($url, $html='') {
		// extract host name
		$host = @parse_url($url, PHP_URL_HOST);
		$host = strtolower($host);
		if (substr($host, 0, 4) == 'www.') $host = substr($host, 4);
		// let's build from site_config/custom/ and standard/
		$config = SiteConfig::build($host);
		// if no match, use defaults. The config is also in SiteConfig's cache: append to a copy.
		$config = $config ? clone $config : new SiteConfig();
		// load fingerprint config?
		if ($config->autodetect_on_failure()) {
			// check HTML for fingerprints
			if (!empty($this->fingerprints) && ($_fphost = $this->findHostUsingFingerprints($html))) {
				if ($config_fingerprint = SiteConfig::build($_fphost)) {
					$this->debug("Appending site config settings from $_fphost (fingerprint match)");
					$config->append($config_fingerprint);
				}
			}
		}
		// load global config?
		if ($config->autodetect_on_failure()) {
			if ($config_global = SiteConfig::build('global', true)) {
				$this->debug('Appending site config settings from global.txt');
				$config->append($config_global);
			}
		}
		return $config;
	}
	
	/** The parser for pages with site config $config: &parser=, else the site config's, else the default. */
	public function parserFor(SiteConfig $config) {
		// from querystring: &parser=xxx, or from site config file: parser: xxx
		$parser = $this->parserOverride ? $this->parserOverride : $config->parser();
		// for backword compatibility...
		if ($parser == 'html5lib') $parser = 'html5php';
		if (!in_array($parser, $this->allowedParsers)) {
			$this->debug("HTML parser $parser not listed, using ".$this->defaultParser." instead");
			$parser = $this->defaultParser;
		}
		return $parser;
	}

	/**
	 * Parse $html as process() would for a page with site config $config, for a look at the page before
	 * process() is called (get_single_page() in makefulltextfeed.php). process() takes this parse over if it
	 * gets the same HTML, rather than parsing it again.
	 */
	public function parse($html, $url, SiteConfig $config) {
		$parser = $this->parserFor($config);
		$readability = new Readability($html, $url, $parser);
		$this->parsed = array($html, $parser, $readability);
		return $readability;
	}

	/** Evaluates an XPath expression (a site config's can be invalid, on which Dom\XPath throws). @return mixed false if invalid */
	public static function evaluate(Dom\XPath $xpath, $expression, ?Dom\Node $context=null) {
		try {
			return @$xpath->evaluate($expression, $context);
		} catch (Error $e) {
			return false;
		}
	}

	// returns true on success, false on failure
	public function process($html, $url) {
		$this->reset();
		// use user submitted config and merge it with regular one
		if (isset($this->userSubmittedConfig)) {
			$this->debug('Using user-submitted site config');
			$this->config = clone $this->userSubmittedConfig;
			if ($this->config->autodetect_on_failure()) {
				$this->debug('Merging user-submitted site config with site config files associated with this URL and/or content');
				$this->config->append($this->buildSiteConfig($url, $html));
			}
		} else {
			$this->config = $this->buildSiteConfig($url, $html);
		}
		
		// do string replacements
		if (!empty($this->config->find_string)) {
			if (count($this->config->find_string) == count($this->config->replace_string)) {
				$html = str_replace($this->config->find_string, $this->config->replace_string, $html, $_count);
				$this->debug("Strings replaced: $_count (find_string and/or replace_string)");
			} else {
				$this->debug('Skipped string replacement - incorrect number of find-replace strings in site config');
			}
			unset($_count);
		}
		
		// load and parse html
		$_parser = $this->parserFor($this->config);
		$this->debug("Attempting to parse HTML with $_parser");
		if ($this->parsed !== null && $this->parsed[0] === $html && $this->parsed[1] === $_parser) {
			$this->readability = $this->parsed[2];
		} else {
			$this->readability = new Readability($html, $url, $_parser);
		}
		$this->parsed = null;
		$dom = $this->readability->dom;
		
		// we use xpath to find elements in the given HTML document
		// see http://en.wikipedia.org/wiki/XPath_1.0
		$xpath = new Dom\XPath($dom);

		// try to get next page link
		foreach ($this->config->next_page_link as $pattern) {
			$elems = self::evaluate($xpath, $pattern);
			if (is_string($elems)) {
				if (trim($elems) === '') continue; // e.g. substring-before() without a match
				$this->nextPageUrl = trim($elems);
				break;
			} elseif ($elems instanceof Dom\NodeList && $elems->length > 0) {
				foreach ($elems as $item) {
					if ($item instanceof Dom\Element && $item->hasAttribute('href')) {
						$this->nextPageUrl = $item->getAttribute('href');
						break 2;
					} elseif ($item instanceof Dom\Attr && $item->value) {
						$this->nextPageUrl = $item->value;
						break 2;
					}
				}
			}
		}
		
		// check if this is a native ad
		foreach ($this->config->native_ad_clue as $pattern) {
			$elems = self::evaluate($xpath, $pattern);
			if ($elems instanceof Dom\NodeList && $elems->length > 0) {
				$this->nativeAd = true;
				break;
			}
		}

		// try to get title
		foreach ($this->config->title as $pattern) {
			// $this->debug("Trying $pattern");
			$elems = self::evaluate($xpath, $pattern);
			if (is_string($elems)) {
				if (trim($elems) === '') continue; // e.g. substring-before() without a match
				$this->title = trim($elems);
				$this->debug('Title expression evaluated as string: '.$this->title);
				$this->debug("...XPath match: $pattern");
				break;
			} elseif ($elems instanceof Dom\NodeList && $elems->length > 0) {
				$this->title = $elems->item(0)->textContent;
				$this->debug('Title matched: '.$this->title);
				$this->debug("...XPath match: $pattern");
				// remove title from document (unless it is in an attribute)
				if (!($elems->item(0) instanceof Dom\Attr)) self::remove($elems->item(0));
				break;
			}
		}
		
		// try to get author (if it hasn't already been set)
		if (empty($this->author)) {
			foreach ($this->config->author as $pattern) {
				$elems = self::evaluate($xpath, $pattern);
				if (is_string($elems)) {
					if (trim($elems) != '') {
						$this->author[] = trim($elems);
						$this->debug('Author expression evaluated as string: '.trim($elems));
						$this->debug("...XPath match: $pattern");
						break;
					}
				} elseif ($elems instanceof Dom\NodeList && $elems->length > 0) {
					foreach ($elems as $elem) {
						if (!isset($elem->parentNode)) continue;
						$this->author[] = trim($elem->textContent);
						$this->debug('Author matched: '.trim($elem->textContent));
					}
					if (!empty($this->author)) {
						$this->debug("...XPath match: $pattern");
						break;
					}
				}
			}
		}
		
		// try to get language: <html lang>, else the last <meta name="DC.language">
		$this->language = trim((string)$dom->documentElement?->getAttribute('lang'));
		if ($this->language === '') {
			foreach ($dom->getElementsByTagName('meta') as $meta) {
				if ($meta->getAttribute('name') === 'DC.language' && $meta->hasAttribute('content')) {
					$this->language = trim($meta->getAttribute('content'));
				}
			}
		}
		if ($this->language !== '') {
			$this->debug('Language matched: '.$this->language);
		} else {
			$this->language = null;
		}

		// try to get Open Graph and Twitter Card elements
		$_head = $dom->getElementsByTagName('head')->item(0);
		if ($_head !== null) {
			foreach ($_head->getElementsByTagName('meta') as $meta) {
				if (!$meta->hasAttribute('content')) continue;
				$_prop = (string)$meta->getAttribute('property');
				$_name = (string)$meta->getAttribute('name');
				if (isset(self::OPENGRAPH[$_prop]) && !isset($this->opengraph[$_prop])) {
					$this->opengraph[$_prop] = $meta->getAttribute('content');
				}
				if (isset(self::TWITTER_CARD[$_name]) && !isset($this->twitterCard[$_name])) {
					$this->twitterCard[$_name] = $meta->getAttribute('content');
				}
			}
			if ($this->opengraph) $this->debug('Extracting Open Graph elements');
			if ($this->twitterCard) $this->debug('Extracting Twiter Card elements');
			unset($_prop, $_name);
		}
		unset($_head);

		// try to get date
		foreach ($this->config->date as $pattern) {
			$elems = self::evaluate($xpath, $pattern);
			if (is_string($elems)) {
				$this->date = strtotime(trim($elems, "; \t\n\r\0\x0B"));				
			} elseif ($elems instanceof Dom\NodeList && $elems->length > 0) {
				$this->date = $elems->item(0)->textContent;
				$this->date = strtotime(trim($this->date, "; \t\n\r\0\x0B"));
				// remove date from document
				// $elems->item(0)->parentNode->removeChild($elems->item(0));
			}
			if (!$this->date) {
				$this->date = null;
			} else {
				$this->debug('Date matched: '.date('Y-m-d H:i:s', $this->date));
				$this->debug("...XPath match: $pattern");
				break;
			}
		}

		// strip elements (using xpath expressions)
		foreach ($this->config->strip as $pattern) {
			$elems = self::evaluate($xpath, $pattern);
			// check for matches
			if ($elems instanceof Dom\NodeList && $elems->length > 0) {
				$this->debug('Stripping '.$elems->length.' elements (strip: '.$pattern.')');
				foreach ($elems as $elem) self::remove($elem);
			}
		}

		// One walk over the document finds the elements to strip below, and those that the detection further
		// down looks at (each step skips those that an earlier one removed or moved, as a query would).
		$marked = $this->findMarkedElements($dom);

		// strip elements using id and class attribute values (strip_id_or_class), images using src attribute values
		// (strip_image_src), elements with Readability.com's and Instapaper.com's ignore class names
		// .entry-unrelated and .instapaper_ignore (see https://www.readability.com/publishers/guidelines/#view-plainGuidelines
		// and http://blog.instapaper.com/post/730281947), and elements that contain style="display: none;".
		// Rules go in that order, each counting what is left of the document when it starts (as one query each did).
		foreach ($marked['strip'] as $rule => $elems) {
			$elems = self::connected($elems);
			if (!$elems) continue;
			$this->debug('Stripping '.count($elems).' '.$rule);
			foreach ($elems as $elem) $elem->remove();
		}

		// strip empty a elements
		$_count = 0;
		foreach (iterator_to_array($dom->getElementsByTagName('a')) as $a) {
			if ($a->firstElementChild === null && trim($a->textContent, " \t\n\r") === '') {
				$a->remove();
				$_count++;
			}
		}
		if ($_count > 0) $this->debug('Stripping '.$_count.' empty a elements');
		unset($_count);

		// Relative srcset URLs are no longer stripped here (3.8 behaviour): since 3.9.5 they are
		// rewritten to absolute form together with src (see make_absolute() in makefulltextfeed.php).
		// To remove srcset from all image elements, site config files can contain: strip: //img/@srcset

		// try to get body
		foreach ($this->config->body as $pattern) {
			$elems = self::evaluate($xpath, $pattern);
			// check for matches
			if ($elems instanceof Dom\NodeList && $elems->length > 0) {
				$this->debug('Body matched');
				$this->debug("...XPath match: $pattern");
				if ($elems->length == 1) {				
					$this->body = $elems->item(0);
					// prune (clean up elements that may not be content)
					if ($this->config->prune()) {
						$this->debug('...pruning content');
						$this->readability->prepArticle($this->body);
					}
					break;
				} else {
					$this->body = $this->readability->createElement('div');
					$this->debug($elems->length.' body elems found');
					$this->appendBodyElements($elems, '...element is child of another body element, skipping.', '...element added to body');
					if ($this->body->hasChildNodes()) break;
				}
			}
		}		
		
		// auto detect?
		$detect_title = $detect_body = $detect_author = $detect_date = false;
		// detect title?
		if (!isset($this->title)) {
			if (empty($this->config->title) || $this->config->autodetect_on_failure()) {
				$detect_title = true;
			}
		}
		// detect body?
		if (!isset($this->body)) {
			if (empty($this->config->body) || $this->config->autodetect_on_failure()) {
				$detect_body = true;
			}
		}
		// detect author?
		if (empty($this->author)) {
			if (empty($this->config->author) || $this->config->autodetect_on_failure()) {
				$detect_author = true;
			}
		}
		// detect date?
		if (!isset($this->date)) {
			if (empty($this->config->date) || $this->config->autodetect_on_failure()) {
				$detect_date = true;
			}
		}

		// check for hNews
		if ($detect_title || $detect_body) {
			// check for hentry
			$hentry = self::connected($marked['hentry'])[0] ?? null;
			if ($hentry !== null) {
				$this->debug('hNews: found hentry');
				
				if ($detect_title) {
					// check for entry-title
					$elem = self::select($hentry, fn($e) => self::hasToken($e->getAttribute('class'), 'entry-title'), true);
					if ($elem !== null) {
						$this->title = $elem->textContent;
						$this->debug('hNews: found entry-title: '.$this->title);
						// remove title from document
						$elem->remove();
						$detect_title = false;
					}
				}
				
				if ($detect_date) {
					// check for time element with pubdate attribute
					$elem = self::select($hentry, fn($e) => ($e->localName === 'time' && $e->hasAttribute('pubdate')) || ($e->localName === 'abbr' && self::hasToken($e->getAttribute('class'), 'published')), true);
					if ($elem !== null) {
						$this->date = strtotime(trim($elem->textContent));
						// remove date from document
						//$elem->remove();
						if ($this->date) {
							$this->debug('hNews: found publication date: '.date('Y-m-d H:i:s', $this->date));
							$detect_date = false;
						} else {
							$this->date = null;
						}
					}
				}

				if ($detect_author) {
					// check for time element with pubdate attribute
					$author = self::select($hentry, fn($e) => self::hasToken($e->getAttribute('class'), 'vcard') && (self::hasToken($e->getAttribute('class'), 'author') || self::hasToken($e->getAttribute('class'), 'byline')), true);
					if ($author !== null) {
						$fn = self::select($author, fn($e) => self::hasToken($e->getAttribute('class'), 'fn'));
						if ($fn) {
							foreach ($fn as $_fn) {
								if (trim($_fn->textContent) != '') {
									$this->author[] = trim($_fn->textContent);
									$this->debug('hNews: found author: '.trim($_fn->textContent));
								}
							}
						} else {
							if (trim($author->textContent) != '') {
								$this->author[] = trim($author->textContent);
								$this->debug('hNews: found author: '.trim($author->textContent));
							}
						}
						$detect_author = empty($this->author);
					}
				}
				
				// check for entry-content.
				// according to hAtom spec, if there are multiple elements marked entry-content,
				// we include all of these in the order they appear - see http://microformats.org/wiki/hatom#Entry_Content
				if ($detect_body) {
					$elems = self::select($hentry, fn($e) => self::hasToken($e->getAttribute('class'), 'entry-content'));
					if ($elems) {
						$this->debug('hNews: found entry-content');
						if (count($elems) == 1) {
							// what if it's empty? (some sites misuse hNews - place their content outside an empty entry-content element)
							$e = $elems[0];
							if (($e->localName == 'img') || (trim($e->textContent) != '')) {
								$this->body = $e;
								// prune (clean up elements that may not be content)
								if ($this->config->prune()) {
									$this->debug('Pruning content');
									$this->readability->prepArticle($this->body);
								}
								$detect_body = false;
							} else {
								$this->debug('hNews: skipping entry-content - appears not to contain content');
							}
							unset($e);
						} else {
							$this->body = $this->readability->createElement('div');
							$this->debug(count($elems).' entry-content elems found');
							$this->appendBodyElements($elems, 'Element is child of another body element, skipping.', 'Element added to body');
							$detect_body = false;
						}
					}
				}
			}
		}

		// check for elements marked with instapaper_title
		if ($detect_title) {
			// check for instapaper_title
			$elem = self::connected($marked['instapaper_title'])[0] ?? null;
			if ($elem !== null) {
				$this->title = $elem->textContent;
				$this->debug('Title found (.instapaper_title): '.$this->title);
				// remove title from document
				$elem->remove();
				$detect_title = false;
			}
		}
		// check for elements marked with instapaper_body
		if ($detect_body) {
			$elem = self::connected($marked['instapaper_body'])[0] ?? null;
			if ($elem !== null) {
				$this->debug('body found (.instapaper_body)');
				$this->body = $elem;
				// prune (clean up elements that may not be content)
				if ($this->config->prune()) {
					$this->debug('Pruning content');
					$this->readability->prepArticle($this->body);
				}
				$detect_body = false;
			}
		}

		// check for elements marked with itemprop="articleBody" (from Schema.org)
		if ($detect_body) {
			$elems = self::connected($marked['articleBody']);
			if ($elems) {
				$this->debug('body found (Schema.org itemprop="articleBody")');
				if (count($elems) == 1) {
					// what if it's empty? (content placed outside an empty itemprop='articleBody' element)
					$e = $elems[0];
					if (($e->localName == 'img') || (trim($e->textContent) != '')) {
						$this->body = $e;
						// prune (clean up elements that may not be content)
						if ($this->config->prune()) {
							$this->debug('Pruning content');
							$this->readability->prepArticle($this->body);
						}
						$detect_body = false;
					} else {
						$this->debug('Schema.org: skipping itemprop="articleBody" - appears not to contain content');
					}
					unset($e);
				} else {
					$this->body = $this->readability->createElement('div');
					$this->debug(count($elems).' itemprop="articleBody" elems found');
					$this->appendBodyElements($elems, 'Element is child of another body element, skipping.', 'Element added to body');
					$detect_body = false;
				}
			}
		}
		
		// Find author in rel="author" marked element
		// We only use this if there's exactly one.
		// If there's more than one, it could indicate more than
		// one author, but it could also indicate that we're processing
		// a page listing different articles with different authors.
		if ($detect_author) {
			$elems = self::connected($marked['author']);
			if (count($elems) == 1) {
				$author = trim($elems[0]->textContent);
				if ($author != '') {
					$this->debug("Author found (rel=\"author\"): $author");
					$this->author[] = $author;
					$detect_author = false;
				}
			}
		}

		// Find date in Open Graph meta element
		// http://ogp.me/#no_vertical
		if ($detect_date) {
			$elems = self::connected($marked['published_time']);
			if (count($elems) == 1) {
				$this->date = strtotime(trim($elems[0]->getAttribute('content')));
				if ($this->date) {
					$this->debug('Date found (article:published_time): '.date('Y-m-d H:i:s', $this->date));
					$detect_date = false;
				} else {
					$this->date = null;
				}
			}
		}

		// Find date in pubdate marked time element
		// For the same reason given above, we only use this
		// if there's exactly one element.
		if ($detect_date) {
			$elems = self::connected($marked['pubdate']);
			if (count($elems) == 1) {
				$this->date = strtotime(trim($elems[0]->textContent));
				// remove date from document
				//$elems[0]->remove();
				if ($this->date) {
					$this->debug('Date found (pubdate marked time element): '.date('Y-m-d H:i:s', $this->date));
					$detect_date = false;
				} else {
					$this->date = null;
				}
			}
		}

		// Look inside JSON-LD elements for title, author and date (3.9.7). Disable per site with: skip_json_ld: yes
		// Everything is read into locals on each call, so nothing carries over between items (3.9.9).
		if (($detect_title || $detect_author || $detect_date) && !$this->config->skip_json_ld()) {
			$_scripts = array();
			foreach (array_slice(self::connected($marked['json_ld']), 0, JsonLd::MAX_SCRIPTS) as $_script) {
				$_scripts[] = $_script->textContent;
			}
			if ($_scripts) {
				$_ld = JsonLd::extract($_scripts);
				if ($detect_title && $_ld['title'] !== null) {
					$this->title = $_ld['title'];
					$this->debug('Title found (JSON-LD): '.$this->title);
					$detect_title = false;
				}
				if ($detect_author && !empty($_ld['authors'])) {
					$this->author = $_ld['authors'];
					$this->debug('Author found (JSON-LD): '.implode(', ', $this->author));
					$detect_author = false;
				}
				if ($detect_date && $_ld['date']) {
					$this->date = $_ld['date'];
					$this->debug('Date found (JSON-LD): '.date('Y-m-d H:i:s', $this->date));
					$detect_date = false;
				}
			}
		}
		unset($marked);

		// still missing title or body, so we detect using Readability
		$success = false;
		if ($detect_title || $detect_body) {
			$this->debug('Using Readability');
			// clone body if we're only using Readability for title (otherwise it may interfere with body element)
			if (isset($this->body)) $this->body = $this->body->cloneNode(true);
			$success = $this->readability->init();
		}
		if ($detect_title) {
			$this->debug('Detecting title');
			$this->title = $this->readability->getTitle()->textContent;
		}
		if ($detect_body && $success) {
			$this->debug('Detecting body');
			$this->body = $this->readability->getContent();
			if ($this->body->childNodes->length == 1 && $this->body->firstChild->nodeType === XML_ELEMENT_NODE) {
				$this->body = $this->body->firstChild;
			}
			// prune (clean up elements that may not be content)
			if ($this->config->prune()) {
				$this->debug('Pruning content');
				$this->readability->prepArticle($this->body);
			}
		}
		if (isset($this->body)) {
			// remove scripts
			$this->readability->removeScripts($this->body);
			// remove any h1-h6 elements that appear as first thing in the body
			// and which match our title
			if (isset($this->title) && ($this->title != '')) {
				$firstChild = $this->body->firstElementChild;
				if ($firstChild !== null
					&& in_array($firstChild->localName, array('h1', 'h2', 'h3', 'h4', 'h5', 'h6'))
					&& (strtolower(trim($firstChild->textContent)) == strtolower(trim($this->title)))) {
						$firstChild->remove();
				}
			}
			// remove image lazy loading - WordPress plugin http://wordpress.org/extend/plugins/lazy-load/
			// the plugin replaces the src attribute to point to a 1x1 gif and puts the original src
			// inside the data-lazy-src attribute. It also places the original image inside a noscript element 
			// next to the amended one.
			// now let's deal with another lazy load technique. Example:
			// <img src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" class="lazyload" 
			// data-src="http://i68.tinypic.com/2jabu8.jpg" alt="Image and video hosting by TinyPic" border="0" />
			foreach (iterator_to_array($this->body->getElementsByTagName('img')) as $e) {
				if (!$e->hasAttribute('data-lazy-src')) continue;
				// let's see if we can grab image from noscript
				$noscript = $e->nextSibling;
				if ($noscript instanceof Dom\Element && $noscript->localName === 'noscript' && $noscript->hasChildNodes()) {
					$noscript->replaceWith(...iterator_to_array($noscript->childNodes));
					$e->remove();
				} else {
					// Use data-lazy-src as src value
					$e->setAttribute('src', $e->getAttribute('data-lazy-src'));
					$e->removeAttribute('data-lazy-src');
				}
			}
			foreach ($this->body->getElementsByTagName('img') as $e) {
				$_src = trim((string)$e->getAttribute('src'));
				if (trim((string)$e->getAttribute('data-src')) !== '' && ($_src === '' || str_contains($_src, 'data:image') || str_contains($_src, '.gif'))) {
					$e->setAttribute('src', $e->getAttribute('data-src'));
					$e->removeAttribute('data-src');
				}
			}
			unset($_src);
			// Strip images?
			if ($this->stripImages) {
				if (in_array($this->body->localName, array('img', 'picture', 'figure', 'figcaption'), true)) {
					$this->body = $this->readability->createElement('div');
				} else {
					// Below the body: it is usually detached from the document (Readability builds it),
					// so absolute paths such as //img never matched and &images=0 silently did nothing (fixed in upstream 3.9.7).
					$_count = 0;
					foreach (array('figure', 'picture', 'img', 'figcaption') as $_tag) {
						foreach (iterator_to_array($this->body->getElementsByTagName($_tag)) as $_elem) {
							// a nested match may already have gone with its ancestor
							$_elem->remove();
							$_count++;
						}
					}
					if ($_count > 0) $this->debug('Stripping images: '.$_count.' img/picture/figure/figcaption elements');
					unset($_count, $_tag, $_elem);
				}
			} else {
				// If there's an og:image, but we have no images in the article, let's place it at the beginning of the article.
				if ($this->config->insert_detected_image() && $this->body->hasChildNodes() && isset($this->opengraph['og:image']) && substr($this->opengraph['og:image'], 0, 4) === 'http') {
					if ($this->body->getElementsByTagName('img')->length === 0) {
						$_img = $this->readability->createElement('img');
						$_img->setAttribute('src', $this->opengraph['og:image']);
						$_img->setAttribute('class', 'ff-og-image-inserted');
						$_div = $this->readability->createElement('div');
						$_div->appendChild($_img);
						$this->body->prepend($_div);
						unset($_img, $_div);
					}
				}
			}
		
			$this->success = true;
		}

		return $this->success;
	}

	/** Moves the elements of a multiple body match into $this->body, except those inside one moved already. */
	private function appendBodyElements($elems, $skipped, $added) {
		foreach ($elems as $elem) {
			if (!isset($elem->parentNode)) continue;
			foreach ($this->body->childNodes as $parent) {
				if ($parent->contains($elem)) {
					$this->debug($skipped);
					continue 2;
				}
			}
			// prune (clean up elements that may not be content)
			if ($this->config->prune()) {
				$this->debug('Pruning content');
				$this->readability->prepArticle($elem);
			}
			$this->debug($added);
			$this->body->appendChild($elem);
		}
	}

	/**
	 * The elements that the built-in rules strip, by rule, and those that the detection looks at, each in
	 * document order. All of them have attributes.
	 */
	private function findMarkedElements(Dom\Document $dom) {
		$unquote = fn($s) => strtr($s, array("'"=>'', '"'=>''));
		// an empty value would match every element
		$ids = array_unique(array_filter(array_map($unquote, $this->config->strip_id_or_class), 'strlen'));
		$srcs = array_unique(array_filter(array_map($unquote, $this->config->strip_image_src), 'strlen'));
		// the strip rules, in the order they apply, keyed by the end of their debug message
		$strip = array();
		foreach ($ids as $s) $strip["elements (strip_id_or_class: $s)"] = array();
		foreach ($srcs as $s) $strip["elements (strip_image_src: $s)"] = array();
		$strip['.entry-unrelated,.instapaper_ignore elements'] = array();
		$strip['elements with inline display:none style'] = array();
		$found = array('strip'=>$strip, 'hentry'=>array(), 'instapaper_title'=>array(), 'instapaper_body'=>array(),
			'articleBody'=>array(), 'author'=>array(), 'published_time'=>array(), 'pubdate'=>array(), 'json_ld'=>array());
		foreach ($dom->getElementsByTagName('*') as $el) {
			if (!$el->hasAttributes()) continue;
			$class = (string)$el->getAttribute('class');
			$id = (string)$el->getAttribute('id');
			$name = $el->localName;
			$rule = null;
			foreach ($ids as $s) {
				if (str_contains($class, $s) || str_contains($id, $s)) {
					$rule = "elements (strip_id_or_class: $s)";
					break;
				}
			}
			if ($rule === null && $name === 'img') {
				foreach ($srcs as $s) {
					if (str_contains((string)$el->getAttribute('src'), $s)) {
						$rule = "elements (strip_image_src: $s)";
						break;
					}
				}
			}
			if ($rule === null && $class !== '' && (self::hasToken($class, 'entry-unrelated') || self::hasToken($class, 'instapaper_ignore'))) {
				$rule = '.entry-unrelated,.instapaper_ignore elements';
			}
			if ($rule === null && str_contains((string)$el->getAttribute('style'), 'display:none')) {
				$rule = 'elements with inline display:none style';
			}
			if ($rule !== null) {
				$found['strip'][$rule][] = $el;
				continue;
			}
			if ($class !== '') {
				foreach (array('hentry', 'instapaper_title', 'instapaper_body') as $token) {
					if (self::hasToken($class, $token)) $found[$token][] = $el;
				}
			}
			if ($el->getAttribute('itemprop') === 'articleBody') $found['articleBody'][] = $el;
			if ($name === 'a' && self::hasToken($el->getAttribute('rel'), 'author')) {
				$found['author'][] = $el;
			} elseif ($name === 'meta' && $el->getAttribute('property') === 'article:published_time' && $el->hasAttribute('content')) {
				$found['published_time'][] = $el;
			} elseif ($name === 'time' && $el->hasAttribute('pubdate')) {
				$found['pubdate'][] = $el;
			} elseif ($name === 'script' && strtolower(trim((string)$el->getAttribute('type'), " \t\n\r")) === 'application/ld+json') {
				$found['json_ld'][] = $el;
			}
		}
		return $found;
	}

	/** The elements still in the document. */
	private static function connected(array $elems) {
		return array_values(array_filter($elems, fn($e) => $e->isConnected));
	}

	/** Elements below $root, in document order, for which $test is true; the first one (or null) if $first. */
	private static function select(Dom\Element $root, callable $test, $first=false) {
		$found = array();
		foreach ($root->getElementsByTagName('*') as $e) {
			if ($test($e)) {
				if ($first) return $e;
				$found[] = $e;
			}
		}
		return $first ? null : $found;
	}

	/**
	 * True if the space-separated list $value has $token, as XPath's
	 * contains(concat(' ', normalize-space(@class), ' '), ' token ') tests.
	 */
	private static function hasToken($value, $token) {
		return $value !== null && $value !== '' && str_contains(' '.strtr($value, "\t\n\r", '   ').' ', " $token ");
	}

	/** Removes a node from the document: an attribute from its element, anything else from its parent. */
	private static function remove(Dom\Node $node) {
		if ($node instanceof Dom\Attr) {
			$node->ownerElement?->removeAttributeNode($node);
		} elseif ($node->parentNode !== null) {
			$node->parentNode->removeChild($node);
		}
	}

	public function setUserSubmittedConfig($config_string) {
		$this->userSubmittedConfig = SiteConfig::build_from_string($config_string);
	}

	public function getContent() {
		return $this->body;
	}

	public function getOpenGraph() {
		return $this->opengraph;
	}

	public function getTwitterCard() {
		return $this->twitterCard;
	}

	public function isNativeAd() {
		return $this->nativeAd;
	}
	
	public function getTitle() {
		return $this->title;
	}
	
	public function getAuthors() {
		return $this->author;
	}
	
	public function getLanguage() {
		return $this->language;
	}
	
	public function getDate() {
		return $this->date;
	}
	
	public function getSiteConfig() {
		return $this->config;
	}
	
	public function getNextPageUrl() {
		return $this->nextPageUrl;
	}
}