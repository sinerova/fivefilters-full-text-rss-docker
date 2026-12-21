<?php
/** 
* Arc90's Readability ported to PHP for FiveFilters.org
* Based on readability.js version 1.7.1 (without multi-page support)
* Updated to allow HTML5 parsing with html5lib
* Updated with lightClean mode to preserve more images and youtube/vimeo/viddler embeds
* Updated to allow HTML5 parsing with Gumbo PHP
* ------------------------------------------------------
* Original URL: http://lab.arc90.com/experiments/readability/js/readability.js
* Arc90's project URL: http://lab.arc90.com/experiments/readability/
* JS Source: http://code.google.com/p/arc90labs-readability
* Ported by: Keyvan Minoukadeh, http://www.keyvan.net
* More information: http://fivefilters.org/content-only/
* License: Apache License, Version 2.0 (text: ../../LICENSE-Apache-2.0.txt)
* Requires: PHP5
* Date: 2017-02-05
*
* Changed in this fork (https://github.com/sinerova/fivefilters-full-text-rss-docker),
* 2026-11-26: removed the mb_convert_encoding(..., 'HTML-ENTITIES') round trip and
* replaced the remaining HTML-ENTITIES conversion with mb_encode_numericentity()
* (HTML-ENTITIES is deprecated since PHP 8.2).
* 2026-12-10: works on the Dom\HTMLDocument from HtmlSanitizer::parse() (PHP's HTML5
* parser, or libxml's imported into it), whose elements are in no namespace. The Gumbo
* and HTML5-PHP parsers and JSLikeHTMLElement are gone: each innerHTML assignment is now
* a DOM operation (divs turned into paragraphs, killBreaks(), the <br> before <p> clean-up,
* footnotes, the body restored for another pass), which also no longer serializes and parses
* the article again. Loops that removed nodes from live node lists walk the tree or a copy
* of the list instead, with the same results. cleanConditionally() reads each element's
* text once, and getInnerText() reads textContent once (it read it three times).
*
* Differences between the PHP port and the original
* ------------------------------------------------------
* Arc90's Readability is designed to run in the browser. It works on the DOM 
* tree (the parsed HTML) after the page's CSS styles have been applied and 
* Javascript code executed. This PHP port does not run inside a browser. 
* We use PHP's ability to parse HTML to build our DOM tree, but we cannot 
* rely on CSS or Javascript support. As such, the results will not always 
* match Arc90's Readability. (For example, if a web page contains CSS style 
* rules or Javascript code which hide certain HTML elements from display, 
* Arc90's Readability will dismiss those from consideration but our PHP port, 
* unable to understand CSS or Javascript, will not know any better.)
* 
* Another significant difference is that the aim of Arc90's Readability is 
* to re-present the main content block of a given web page so users can 
* read it more easily in their browsers. Correct identification, clean up, 
* and separation of the content block is only a part of this process. 
* This PHP port is only concerned with this part, it does not include code 
* that relates to presentation in the browser - Arc90 already do 
* that extremely well, and for PDF output there's FiveFilters.org's 
* PDF Newspaper: http://fivefilters.org/pdf-newspaper/.
* 
* Finally, this class contains methods that might be useful for developers 
* working on HTML document fragments. So without deviating too much from 
* the original code (which I don't want to do because it makes debugging 
* and updating more difficult), I've tried to make it a little more 
* developer friendly. You should be able to use the methods here on 
* existing Dom\Element objects without passing an entire HTML document to 
* be parsed.
*/

class Readability
{
	public $version = '1.7.1-without-multi-page';
	public $convertLinksToFootnotes = false;
	public $revertForcedParagraphElements = true;
	public $articleTitle;
	public $articleContent;
	public $dom = null;
	public $url = null; // optional - URL where HTML was retrieved
	public $debug = false;
	public $lightClean = true; // preserves more content (experimental) added 2012-09-19
	protected $body = null; // 
	protected $bodyCache = null; // A copy of the body in case we need to re-use it later
	protected $flags = 7; // 1 | 2 | 4;   // Start with all flags set.
	protected $success = false; // indicates whether we were able to extract or not
	
	/**
	* All of the regular expressions in use within readability.
	* Defined up here so we don't instantiate them repeatedly in loops.
	**/
	public $regexps = array(
		'unlikelyCandidates' => '/combx|comment|community|disqus|extra|foot|header|menu|remark|rss|shoutbox|sidebar|sponsor|ad-break|agegate|pagination|pager|popup/i',
		'okMaybeItsACandidate' => '/and|article|body|column|main|shadow/i',
		'positive' => '/article|body|content|entry|hentry|main|page|attachment|pagination|post|text|blog|story/i',
		'negative' => '/combx|comment|com-|contact|foot|footer|_nav|footnote|masthead|media|meta|outbrain|promo|related|scroll|shoutbox|sidebar|sponsor|shopping|tags|tool|widget/i',
		// Tested against the names of descendant elements (and the text of comments), as it was against the
		// serialized markup: a prefix, so <a also matches abbr, article, aside and audio, <p also picture.
		'divToPElements' => '/^(a|blockquote|dl|div|img|ol|p|pre|table|ul)/i',
		'replaceBrs' => '/(?:<br[^>]*+>[ \n\r\t]*+){2,}+/i', // possessive: no limit to the number of <br>s
		'replaceFonts' => '/<(\/?)font[^>]*>/i',
		// 'trimRe' => '/^\s+|\s+$/g', // PHP has trim()
		'normalize' => '/\s{2,}/',
		'video' => '!//(player\.|www\.)?(youtube\.com|vimeo\.com|viddler\.com|soundcloud\.com|twitch\.tv|openload\.co)!i',
		'skipFootnoteLink' => '/^\s*(\[?[a-z0-9]{1,2}\]?|^|edit|citation needed)\s*$/i'
	);	
	
	/* constants */
	const FLAG_STRIP_UNLIKELYS = 1;
	const FLAG_WEIGHT_CLASSES = 2;
	const FLAG_CLEAN_CONDITIONALLY = 4;

	/** White space as \s matched it in the serialized markup (no /u). */
	const WHITESPACE = " \t\n\x0B\f\r";
	
	/**
	* Create instance of Readability
	* @param string UTF-8 encoded string
	* @param string (optional) URL associated with HTML (used for footnotes)
	* @param string which parser to use for turning raw HTML into a DOM tree: 'libxml', or the HTML5 parser for
	*        anything else ('html5php', 'html5lib'); see HtmlSanitizer::parse()
	*/	
	function __construct($html, $url=null, $parser='libxml')
	{
		$this->url = $url;
		/* Turn all double <br>s into <p>s */
		$html = preg_replace($this->regexps['replaceBrs'], '</p><p>', $html);
		$html = preg_replace($this->regexps['replaceFonts'], '<$1span>', $html);
		$this->dom = HtmlSanitizer::parse($html, $parser);
	}

	/**
	* Create an element in this document, in no namespace like the parsed ones.
	* (Dom\HTMLDocument::createElement() would put it in the HTML namespace, where XPath does not find it.)
	*
	* @return Dom\Element
	*/
	public function createElement($name) {
		return $this->dom->createElementNS(null, $name);
	}

	/**
	* Get article title element
	* @return Dom\Element
	*/
	public function getTitle() {
		return $this->articleTitle;
	}
	
	/**
	* Get article content element
	* @return Dom\Element
	*/
	public function getContent() {
		return $this->articleContent;
	}	
	
	/**
	* Runs readability.
	* 
	* Workflow:
	*  1. Prep the document by removing script tags, css, etc.
	*  2. Build readability's DOM tree.
	*  3. Grab the article content from the current dom tree.
	*  4. Replace the current DOM tree with the new one.
	*  5. Read peacefully.
	*
	* @return boolean true if we found content, false otherwise
	**/
	public function init()
	{
		if (!isset($this->dom->documentElement)) return false;
		$this->removeScripts($this->dom);
		
		// Assume successful outcome
		$this->success = true;

		$bodyElems = $this->dom->getElementsByTagName('body');
		if ($bodyElems->length > 0) {
			if ($this->bodyCache === null) {
				$this->bodyCache = $bodyElems->item(0)->cloneNode(true);
			}
			if ($this->body === null) {
				$this->body = $bodyElems->item(0);
			}
		}

		$this->prepDocument();

		/* Build readability's DOM tree */
		$overlay        = $this->createElement('div');
		$innerDiv       = $this->createElement('div');
		$articleTitle   = $this->getArticleTitle();
		$articleContent = $this->grabArticle();

		if (!$articleContent) {
			$this->success = false;
			$articleContent = $this->createElement('div');
			$articleContent->setAttribute('id', 'readability-content');
			$p = $this->createElement('p');
			$p->textContent = 'Sorry, Readability was unable to parse this page for content.';
			$articleContent->appendChild($p);
		}
		
		$overlay->setAttribute('id', 'readOverlay');
		$innerDiv->setAttribute('id', 'readInner');

		/* Glue the structure of our document together. */
		$innerDiv->appendChild($articleTitle);
		$innerDiv->appendChild($articleContent);
		$overlay->appendChild($innerDiv);
		
		/* Clear the old HTML, insert the new content. */
		$this->body->replaceChildren($overlay);
		$this->body->removeAttribute('style');

		$this->postProcessContent($articleContent);
		
		// Set title and content instance variables
		$this->articleTitle = $articleTitle;
		$this->articleContent = $articleContent;
		
		return $this->success;
	}
	
	/**
	* Debug
	*/
	protected function dbg($msg) {
		if ($this->debug) echo '* ',$msg, "\n";
	}
	
	/**
	* Run any post-process modifications to article content as necessary.
	*
	* @param Dom\Element
	* @return void
	*/
	public function postProcessContent($articleContent) {
		if ($this->convertLinksToFootnotes && !preg_match('/wikipedia\.org/', (string)$this->url)) { 
			$this->addFootnotes($articleContent);
		}
	}
	
	/**
	* Get the article title as an H1.
	*
	* @return Dom\Element
	*/
	protected function getArticleTitle() {
		$curTitle = $origTitle = $this->getInnerText($this->dom->getElementsByTagName('title')->item(0));
		
		if (preg_match('/ [\|\-] /', $curTitle))
		{
			$curTitle = preg_replace('/(.*)[\|\-] .*/i', '$1', $origTitle);
			
			if (count(explode(' ', $curTitle)) < 3) {
				$curTitle = preg_replace('/[^\|\-]*[\|\-](.*)/i', '$1', $origTitle);
			}
		}
		else if (strpos($curTitle, ': ') !== false)
		{
			$curTitle = preg_replace('/.*:(.*)/i', '$1', $origTitle);

			if (count(explode(' ', $curTitle)) < 3) {
				$curTitle = preg_replace('/[^:]*[:](.*)/i','$1', $origTitle);
			}
		}
		else if(strlen($curTitle) > 150 || strlen($curTitle) < 15)
		{
			$hOnes = $this->dom->getElementsByTagName('h1');
			if($hOnes->length == 1)
			{
				$curTitle = $this->getInnerText($hOnes->item(0));
			}
		}

		$curTitle = trim($curTitle);

		if (count(explode(' ', $curTitle)) <= 4) {
			$curTitle = $origTitle;
		}
		
		$articleTitle = $this->createElement('h1');
		$articleTitle->textContent = $curTitle;
		
		return $articleTitle;
	}
	
	/**
	* Prepare the HTML document for readability to scrape it.
	* This includes things like stripping javascript, CSS, and handling terrible markup.
	* 
	* @return void
	**/
	protected function prepDocument() {
		/**
		* In some cases a body element can't be found (if the HTML is totally hosed for example)
		* so we create a new body node and append it to the document.
		*/
		if ($this->body === null)
		{
			$this->body = $this->createElement('body');
			$this->dom->documentElement->appendChild($this->body);
		}
		$this->body->setAttribute('id', 'readabilityBody');

		/* Remove all style tags in head */
		foreach (iterator_to_array($this->dom->getElementsByTagName('style')) as $style) {
			$style->remove();
		}

		/* Turn all double br's into p's */
		/* Note, this is pretty costly as far as processing goes. Maybe optimize later. */
		//document.body.innerHTML = document.body.innerHTML.replace(readability.regexps.replaceBrs, '</p><p>').replace(readability.regexps.replaceFonts, '<$1span>');
		// We do this in the constructor for PHP as that's when we have raw HTML - before parsing it into a DOM tree.
		// Manipulating innerHTML as it's done in JS is not possible in PHP.
	}

	/**
	* For easier reading, convert this document to have footnotes at the bottom rather than inline links.
	* @see http://www.roughtype.com/archives/2010/05/experiments_in.php
	*
	* @return void
	**/
	public function addFootnotes($articleContent) {
		$footnotesWrapper = $this->createElement('div');
		$footnotesWrapper->setAttribute('id', 'readability-footnotes');
		$footnotesWrapper->appendChild($this->createElement('h3'))->textContent = 'References';
		
		$articleFootnotes = $this->createElement('ol');
		$articleFootnotes->setAttribute('id', 'readability-footnotes-list');
		$footnotesWrapper->appendChild($articleFootnotes);
		
		$linkCount = 0;
		// A copy of the list: the reference links added below are not footnoted again.
		foreach (iterator_to_array($articleContent->getElementsByTagName('a')) as $articleLink)
		{
			$footnoteLink = $articleLink->cloneNode(true);
			$linkDomain   = @parse_url((string)$footnoteLink->getAttribute('href'), PHP_URL_HOST);
			if (!$linkDomain && isset($this->url)) $linkDomain = @parse_url($this->url, PHP_URL_HOST);
			//linkDomain   = footnoteLink.host ? footnoteLink.host : document.location.host,
			$linkText     = $this->getInnerText($articleLink);
			
			if ((strpos((string)$articleLink->getAttribute('class'), 'readability-DoNotFootnote') !== false) || preg_match($this->regexps['skipFootnoteLink'], $linkText)) {
				continue;
			}
			
			$linkCount++;

			/** Add a superscript reference after the article link */
			$refLink = $this->createElement('a');
			$refLink->setAttribute('href', '#readabilityFootnoteLink-' . $linkCount);
			$refLink->appendChild($this->createElement('small'))->appendChild($this->createElement('sup'))->textContent = '[' . $linkCount . ']';
			$refLink->setAttribute('class', 'readability-DoNotFootnote');
			$refLink->setAttribute('style', 'color: inherit;');
			$articleLink->after($refLink);

			$articleLink->setAttribute('style', 'color: inherit; text-decoration: none;');
			$articleLink->setAttribute('name', 'readabilityLink-' . $linkCount);

			$footnote = $this->createElement('li');
			$backLink = $footnote->appendChild($this->createElement('small'))->appendChild($this->createElement('sup'))->appendChild($this->createElement('a'));
			$backLink->setAttribute('href', '#readabilityLink-' . $linkCount);
			$backLink->setAttribute('title', 'Jump to Link in Article');
			$backLink->textContent = '^';
			$footnote->append(' ');

			$footnoteLink->textContent = ($footnoteLink->getAttribute('title') != '' ? $footnoteLink->getAttribute('title') : $linkText);
			$footnoteLink->setAttribute('name', 'readabilityFootnoteLink-' . $linkCount);
			
			$footnote->appendChild($footnoteLink);
			if ($linkDomain) $footnote->appendChild($this->createElement('small'))->textContent = ' (' . $linkDomain . ')';
			
			$articleFootnotes->appendChild($footnote);
		}

		if ($linkCount > 0) {
			$articleContent->appendChild($footnotesWrapper);           
		}
	}

	/**
	* Reverts P elements with class 'readability-styled'
	* to text nodes - which is what they were before.
	*
	* @param Dom\Element
	* @return void
	*/
	function revertReadabilityStyledElements($articleContent) {
		foreach (iterator_to_array($articleContent->getElementsByTagName('p')) as $e) {
			if ($e->getAttribute('class') === 'readability-styled') {
				$e->replaceWith($e->textContent);
			}
		}
	}
	
	/**
	* Prepare the article node for display. Clean out any inline styles,
	* iframes, forms, strip extraneous <p> tags, etc.
	*
	* @param Dom\Element
	* @return void
	*/
	function prepArticle($articleContent) {
		$this->cleanStyles($articleContent);
		$this->killBreaks($articleContent);
		if ($this->revertForcedParagraphElements) {
			$this->revertReadabilityStyledElements($articleContent);
		}

		/* Clean out junk from the article content */
		$this->cleanConditionally($articleContent, 'form');
		$this->clean($articleContent, 'object');
		$this->clean($articleContent, 'h1');

		/**
		* If there is only one h2, they are probably using it
		* as a header and not a subheader, so remove it since we already have a header.
		***/
		if (!$this->lightClean && ($articleContent->getElementsByTagName('h2')->length == 1)) {
			$this->clean($articleContent, 'h2'); 
		}
		$this->clean($articleContent, 'iframe');

		$this->cleanHeaders($articleContent);

		/* Do these last as the previous stuff may have removed junk that will affect these */
		$this->cleanConditionally($articleContent, 'table');
		$this->cleanConditionally($articleContent, 'ul');
		$this->cleanConditionally($articleContent, 'div');

		/* Remove extra paragraphs */
		foreach (array_reverse(iterator_to_array($articleContent->getElementsByTagName('p'))) as $p)
		{
			$imgCount    = $p->getElementsByTagName('img')->length;
			$embedCount  = $p->getElementsByTagName('embed')->length;
			$objectCount = $p->getElementsByTagName('object')->length;
			$iframeCount = $p->getElementsByTagName('iframe')->length;
			
			if ($imgCount === 0 && $embedCount === 0 && $objectCount === 0 && $iframeCount === 0 && $this->getInnerText($p, false) == '')
			{
				$p->remove();
			}
		}

		/* Remove a <br> (and the white space after it) that comes just before a paragraph */
		//articleContent.innerHTML = articleContent.innerHTML.replace(/<br[^>]*>\s*<p/gi, '<p');
		foreach (iterator_to_array($articleContent->getElementsByTagName('br')) as $br) {
			$next = $br->nextSibling;
			$gap = array();
			while ($next instanceof Dom\Text && strspn($next->data, self::WHITESPACE) === strlen($next->data)) {
				$gap[] = $next;
				$next = $next->nextSibling;
			}
			// <p also matches pre, picture, param, ... (see divToPElements)
			if ($next instanceof Dom\Element && strncasecmp($next->localName, 'p', 1) === 0) {
				foreach ($gap as $text) $text->remove();
				$br->remove();
			}
		}
	}
	
	/**
	* Initialize a node with the readability object. Also checks the
	* className/id for special names to add to its score.
	*
	* @param Element
	* @return void
	**/
	protected function initializeNode($node) {
		$readability = $this->dom->createAttribute('readability');
		$readability->value = 0; // this is our contentScore
		$node->setAttributeNode($readability);		         

		switch (strtoupper($node->tagName)) { // unsure if strtoupper is needed, but using it just in case
			case 'DIV':
				$readability->value += 5;
				break;

			case 'PRE':
			case 'TD':
			case 'BLOCKQUOTE':
				$readability->value += 3;
				break;
				
			case 'ADDRESS':
			case 'OL':
			case 'UL':
			case 'DL':
			case 'DD':
			case 'DT':
			case 'LI':
			case 'FORM':
				$readability->value -= 3;
				break;

			case 'H1':
			case 'H2':
			case 'H3':
			case 'H4':
			case 'H5':
			case 'H6':
			case 'TH':
				$readability->value -= 5;
				break;
		}
		$readability->value += $this->getClassWeight($node);
	}

	/**
	* The element after $node in document order, inside $root. Its descendants are skipped if $skipChildren.
	*
	* @return Dom\Element|null
	*/
	protected static function nextElement($node, $root, $skipChildren=false) {
		if (!$skipChildren && $node->firstElementChild !== null) return $node->firstElementChild;
		for (; $node !== null && $node !== $root; $node = $node->parentNode) {
			if ($node->nextElementSibling !== null) return $node->nextElementSibling;
		}
		return null;
	}

	/**
	* True if a descendant of $node is one of the block elements in divToPElements (or a comment's text
	* mentions one).
	*
	* @return boolean
	*/
	protected function hasBlockChild($node) {
		$n = $node->firstChild;
		while ($n !== null) {
			if ($n instanceof Dom\Element) {
				if (preg_match($this->regexps['divToPElements'], $n->localName)) return true;
				if ($n->firstChild !== null) {
					$n = $n->firstChild;
					continue;
				}
			} elseif ($n instanceof Dom\Comment && preg_match('/<(a|blockquote|dl|div|img|ol|p|pre|table|ul)/i', $n->data)) {
				return true;
			}
			while ($n !== $node && $n->nextSibling === null) $n = $n->parentNode;
			$n = ($n === $node) ? null : $n->nextSibling;
		}
		return false;
	}
	
	/***
	* grabArticle - Using a variety of metrics (content score, classname, element types), find the content that is
	*               most likely to be the stuff a user wants to read. Then return it wrapped up in a div.
	*
	* @return Dom\Element
	**/
	protected function grabArticle($page=null) {
		$stripUnlikelyCandidates = $this->flagIsActive(self::FLAG_STRIP_UNLIKELYS);
		if (!$page) $page = $this->dom;
		/**
		* First, node prepping. Trash nodes that look cruddy (like ones with the class name "comment", etc), and turn divs
		* into P tags where they have been used inappropriately (as in, where they contain no other block level elements.)
		*
		* Every element in the page, in document order: the page's elements as a live list would give them, walked
		* by hand so that elements can be removed and replaced on the way.
		**/
		$nodesToScore = array();
		$node = ($page instanceof Dom\Document) ? $page->documentElement : $page->firstElementChild;
		while ($node !== null) {
			$tagName = strtoupper($node->tagName);
			/* Remove unlikely candidates */
			if ($stripUnlikelyCandidates) {
				$unlikelyMatchString = $node->getAttribute('class') . $node->getAttribute('id');
				if (
					preg_match($this->regexps['unlikelyCandidates'], $unlikelyMatchString) &&
					!preg_match($this->regexps['okMaybeItsACandidate'], $unlikelyMatchString) &&
					$tagName != 'BODY'
				)
				{
					$this->dbg('Removing unlikely candidate - ' . $unlikelyMatchString);
					$next = self::nextElement($node, $page, true);
					$node->remove();
					$node = $next;
					continue;
				}               
			}

			if ($tagName == 'P' || $tagName == 'TD' || $tagName == 'PRE') {
				$nodesToScore[] = $node;
			}

			/* Turn all divs that don't have children block level elements into p's */
			if ($tagName == 'DIV') {
				if (!$this->hasBlockChild($node)) {
					//$this->dbg('Altering div to p');
					$newNode = $this->createElement('p');
					$newNode->append(...iterator_to_array($node->childNodes));
					$node->replaceWith($newNode);
					$nodesToScore[] = $newNode;
					$node = $newNode;
				}
				else
				{
					/* EXPERIMENTAL */
					// TODO: change these p elements back to text nodes after processing
					foreach (iterator_to_array($node->childNodes) as $childNode) {
						if ($childNode->nodeType == XML_TEXT_NODE) {
							//$this->dbg('replacing text node with a p tag with the same content.');
							$p = $this->createElement('p');
							$p->textContent = $childNode->data;
							$p->setAttribute('style', 'display: inline;');
							$p->setAttribute('class', 'readability-styled');
							$childNode->replaceWith($p);
						}
					}
				}
			}
			$node = self::nextElement($node, $page);
		}
		
		/**
		* Loop through all paragraphs, and assign a score to them based on how content-y they look.
		* Then add their score to their parent node.
		*
		* A score is determined by things like number of commas, class names, etc. Maybe eventually link density.
		**/
		$candidates = array();
		foreach ($nodesToScore as $nodeToScore) {
			$parentNode      = $nodeToScore->parentNode;
			if (!($parentNode instanceof Dom\Element)) {
				continue;
			}
			$grandParentNode = ($parentNode->parentNode instanceof Dom\Element) ? $parentNode->parentNode : null;
			$innerText       = $this->getInnerText($nodeToScore);

			/* If this paragraph is less than 25 characters, don't even count it. */
			if(strlen($innerText) < 25) {
				continue;
			}

			/* Initialize readability data for the parent. */
			if (!$parentNode->hasAttribute('readability')) 
			{
				$this->initializeNode($parentNode);
				$candidates[] = $parentNode;
			}

			/* Initialize readability data for the grandparent. */
			if ($grandParentNode && !$grandParentNode->hasAttribute('readability'))
			{
				$this->initializeNode($grandParentNode);
				$candidates[] = $grandParentNode;
			}

			$contentScore = 0;

			/* Add a point for the paragraph itself as a base. */
			$contentScore++;

			/* Add points for any commas within this paragraph */
			$contentScore += count(explode(',', $innerText));
			
			/* For every 100 characters in this paragraph, add another point. Up to 3 points. */
			$contentScore += min(floor(strlen($innerText) / 100), 3);
			
			/* Add the score to the parent. The grandparent gets half. */
			$parentNode->getAttributeNode('readability')->value += $contentScore;

			if ($grandParentNode) {
				$grandParentNode->getAttributeNode('readability')->value += $contentScore/2;             
			}
		}

		/**
		* After we've calculated scores, loop through all of the possible candidate nodes we found
		* and find the one with the highest score.
		**/
		$topCandidate = null;
		foreach ($candidates as $candidate)
		{
			/**
			* Scale the final candidates score based on link density. Good content should have a
			* relatively small link density (5% or less) and be mostly unaffected by this operation.
			**/
			$readability = $candidate->getAttributeNode('readability');
			$readability->value = $readability->value * (1-$this->getLinkDensity($candidate));

			$this->dbg('Candidate: ' . $candidate->tagName . ' (' . $candidate->getAttribute('class') . ':' . $candidate->getAttribute('id') . ') with score ' . $readability->value);

			if (!$topCandidate || $readability->value > (int)$topCandidate->getAttribute('readability')) {
				$topCandidate = $candidate;
			}
		}

		/**
		* If we still have no top candidate, just use the body as a last resort.
		* We also have to copy the body node so it is something we can modify.
		**/
		if ($topCandidate === null || strtoupper($topCandidate->tagName) == 'BODY')
		{
			$topCandidate = $this->createElement('div');
			$root = ($page instanceof Dom\Document) ? $page->documentElement : $page;
			if ($root !== null) {
				// Copies, as the original's innerHTML assignments made, so that $this->body is not part of the article.
				foreach (iterator_to_array($root->childNodes) as $child) {
					$topCandidate->appendChild($child->cloneNode(true));
				}
				$root->replaceChildren($topCandidate);
			}
			$this->initializeNode($topCandidate);
		}

		/**
		* Now that we have the top candidate, look through its siblings for content that might also be related.
		* Things like preambles, content split by ads that we removed, etc.
		**/
		$articleContent        = $this->createElement('div');
		$articleContent->setAttribute('id', 'readability-content');
		$siblingScoreThreshold = max(10, ((int)$topCandidate->getAttribute('readability')) * 0.2);
		// A copy of the list: appending a sibling to the article removes it from its parent.
		$siblingNodes          = ($topCandidate->parentNode !== null) ? iterator_to_array($topCandidate->parentNode->childNodes) : array();

		foreach ($siblingNodes as $siblingNode)
		{
			$append      = false;
			$isElement   = ($siblingNode instanceof Dom\Element);

			$this->dbg('Looking at sibling node: ' . $siblingNode->nodeName . (($isElement && $siblingNode->hasAttribute('readability')) ? (' with score ' . $siblingNode->getAttribute('readability')) : ''));

			//dbg('Sibling has score ' . ($siblingNode->readability ? siblingNode.readability.contentScore : 'Unknown'));

			if ($siblingNode === $topCandidate)
			{
				$append = true;
			}

			$contentBonus = 0;
			/* Give a bonus if sibling nodes and top candidates have the example same classname */
			if ($isElement && $siblingNode->getAttribute('class') == $topCandidate->getAttribute('class') && $topCandidate->getAttribute('class') != '') {
				$contentBonus += ((int)$topCandidate->getAttribute('readability')) * 0.2;
			}

			if ($isElement && $siblingNode->hasAttribute('readability') && (((int)$siblingNode->getAttribute('readability')) + $contentBonus) >= $siblingScoreThreshold)
			{
				$append = true;
			}
			
			if (strtoupper($siblingNode->nodeName) == 'P') {
				$linkDensity = $this->getLinkDensity($siblingNode);
				$nodeContent = $this->getInnerText($siblingNode);
				$nodeLength  = strlen($nodeContent);
				
				if ($nodeLength > 80 && $linkDensity < 0.25)
				{
					$append = true;
				}
				else if ($nodeLength < 80 && $linkDensity === 0 && preg_match('/\.( |$)/', $nodeContent))
				{
					$append = true;
				}
			}

			if ($append)
			{
				$this->dbg('Appending node: ' . $siblingNode->nodeName);

				$sibNodeName = strtoupper($siblingNode->nodeName);
				if ($sibNodeName != 'DIV' && $sibNodeName != 'P') {
					/* We have a node that isn't a common block level element, like a form or td tag. Turn it into a div so it doesn't get filtered out later by accident. */
					
					$this->dbg('Altering siblingNode of ' . $sibNodeName . ' to div.');
					$nodeToAppend = $this->createElement('div');
					$nodeToAppend->setAttribute('id', (string)$siblingNode->getAttribute('id'));
					// A copy of the content, as the original's innerHTML assignment made: the sibling stays where it is.
					foreach ($siblingNode->childNodes as $child) {
						$nodeToAppend->appendChild($child->cloneNode(true));
					}
				} else {
					$nodeToAppend = $siblingNode;
				}
				
				/* To ensure a node does not interfere with readability styles, remove its classnames */
				$nodeToAppend->removeAttribute('class');

				/* Append sibling and subtract from our list because it removes the node when you append to another node */
				$articleContent->appendChild($nodeToAppend);
			}
		}

		/**
		* So we have all of the content that we need. Now we clean it up for presentation.
		**/
		$this->prepArticle($articleContent);

		/**
		* Now that we've gone through the full algorithm, check to see if we got any meaningful content.
		* If we didn't, we may need to re-run grabArticle with different flags set. This gives us a higher
		* likelihood of finding the content, and the sieve approach gives us a higher likelihood of
		* finding the -right- content.
		**/
		if (strlen($this->getInnerText($articleContent, false)) < 250)
		{
			// Restore the body as it was before the first pass.
			$this->body->replaceChildren();
			if ($this->bodyCache !== null) {
				$this->body->append(...iterator_to_array($this->bodyCache->cloneNode(true)->childNodes));
			}
			
			if ($this->flagIsActive(self::FLAG_STRIP_UNLIKELYS)) {
				$this->removeFlag(self::FLAG_STRIP_UNLIKELYS);
				return $this->grabArticle($this->body);
			}
			else if ($this->flagIsActive(self::FLAG_WEIGHT_CLASSES)) {
				$this->removeFlag(self::FLAG_WEIGHT_CLASSES);
				return $this->grabArticle($this->body);              
			}
			else if ($this->flagIsActive(self::FLAG_CLEAN_CONDITIONALLY)) {
				$this->removeFlag(self::FLAG_CLEAN_CONDITIONALLY);
				return $this->grabArticle($this->body);
			}
			else {
				return false;
			}
		}
		return $articleContent;
	}
	
	/**
	* Remove script tags from document
	*
	* @param Dom\Document|Dom\Element
	* @return void
	*/
	public function removeScripts($doc) {
		foreach (iterator_to_array($doc->getElementsByTagName('script')) as $script) {
			$script->remove();
		}
	}
	
	/**
	* Get the inner text of a node.
	* This also strips out any excess whitespace to be found.
	*
	* @param Dom\Element $
	* @param boolean $normalizeSpaces (default: true)
	* @return string
	**/
	public function getInnerText($e, $normalizeSpaces=true) {
		// Each read of textContent builds the text of the whole subtree again, so read it once. ($e can be null.)
		$textContent = trim((string)($e->textContent ?? ''));
		return $normalizeSpaces ? preg_replace($this->regexps['normalize'], ' ', $textContent) : $textContent;
	}

	/**
	* Get the number of times a string $s appears in the node $e.
	*
	* @param Dom\Element $e
	* @param string - what to count. Default is ","
	* @return number (integer)
	**/
	public function getCharCount($e, $s=',') {
		return substr_count($this->getInnerText($e), $s);
	}

	/**
	* Remove the style attribute on every $e and under.
	*
	* @param Dom\Element $e
	* @return void
	*/
	public function cleanStyles($e) {
		if (!is_object($e)) return;
		foreach ($e->getElementsByTagName('*') as $elem) {
			$elem->removeAttribute('style');
		}
	}
	
	/**
	* Get the density of links as a percentage of the content
	* This is the amount of text that is inside a link divided by the total text in the node.
	* 
	* @param Dom\Element $e
	* @param string $innerText the element's getInnerText(), if the caller has it already
	* @return number (float)
	*/
	public function getLinkDensity($e, $innerText=null) {
		$textLength = strlen($innerText ?? $this->getInnerText($e));
		if ($textLength === 0) {
			return 0;
		}
		$linkLength = 0;
		foreach ($e->getElementsByTagName('a') as $link) {
			$linkLength += strlen($this->getInnerText($link));
		}
		return $linkLength / $textLength;
	}
	
	/**
	* Get an elements class/id weight. Uses regular expressions to tell if this 
	* element looks good or bad.
	*
	* @param Dom\Element $e
	* @return number (Integer)
	*/
	public function getClassWeight($e) {
		if(!$this->flagIsActive(self::FLAG_WEIGHT_CLASSES)) {
			return 0;
		}

		$weight = 0;

		/* Look for a special classname */
		$class = (string)$e->getAttribute('class');
		if ($class != '')
		{
			if (preg_match($this->regexps['negative'], $class)) {
				$weight -= 25;
			}
			if (preg_match($this->regexps['positive'], $class)) {
				$weight += 25;
			}
		}

		/* Look for a special ID */
		$id = (string)$e->getAttribute('id');
		if ($id != '')
		{
			if (preg_match($this->regexps['negative'], $id)) {
				$weight -= 25;
			}
			if (preg_match($this->regexps['positive'], $id)) {
				$weight += 25;
			}
		}
		return $weight;
	}

	/**
	* Remove extraneous break tags from a node: a run of <br>s, with only white space between them, becomes one
	* <br>, and the white space after it goes. (Formerly a regular expression on the serialized markup, which
	* matched <br>s without attributes.)
	*
	* @param Dom\Element $node
	* @return void
	*/
	public function killBreaks($node) {
		foreach (iterator_to_array($node->getElementsByTagName('br')) as $br) {
			if ($br->parentNode === null || $br->hasAttributes()) continue; // removed below, or not matched
			for ($next = $br->nextSibling; $next !== null; $next = $br->nextSibling) {
				if ($next instanceof Dom\Text) {
					$rest = ltrim($next->data, self::WHITESPACE);
					if ($rest !== '') {
						$next->data = $rest;
						break;
					}
				} elseif (!($next instanceof Dom\Element && $next->localName === 'br' && !$next->hasAttributes())) {
					break;
				}
				$next->remove();
			}
		}
	}

	/**
	* Clean a node of all elements of type "tag".
	* (Unless it's a youtube/vimeo video. People love movies.)
	*
	* Updated 2012-09-18 to preserve youtube/vimeo iframes
	*
	* @param Dom\Element $e
	* @param string $tag
	* @return void
	*/
	public function clean($e, $tag) {
		$isEmbed = ($tag == 'iframe' || $tag == 'object' || $tag == 'embed');
		
		foreach (array_reverse(iterator_to_array($e->getElementsByTagName($tag))) as $target) {
			/* Allow youtube and vimeo videos through as people usually want to see those. */
			if ($isEmbed) {
				$attributeValues = '';
				foreach ($target->attributes as $attribute) {
					$attributeValues .= $attribute->value . '|';
				}
				
				/* First, check the elements attributes to see if any of them contain youtube or vimeo */
				if (preg_match($this->regexps['video'], $attributeValues)) {
					continue;
				}

				/* Then check the elements inside this element for the same. */
				if (preg_match($this->regexps['video'], $target->innerHTML)) {
					continue;
				}
			}
			$target->remove();
		}
	}
	
	/**
	* Clean an element of all tags of type "tag" if they look fishy.
	* "Fishy" is an algorithm based on content length, classnames, 
	* link density, number of images & embeds, etc.
	*
	* @param Dom\Element $e
	* @param string $tag
	* @return void
	*/
	public function cleanConditionally($e, $tag) {
		if (!$this->flagIsActive(self::FLAG_CLEAN_CONDITIONALLY)) {
			return;
		}

		/**
		* Gather counts for other typical elements embedded within.
		* Traverse backwards so we can remove nodes at the same time without effecting the traversal.
		*
		* TODO: Consider taking into account original contentScore here.
		*/
		foreach (array_reverse(iterator_to_array($e->getElementsByTagName($tag))) as $node) {
			$weight = $this->getClassWeight($node);
			$contentScore = ($node->hasAttribute('readability')) ? (int)$node->getAttribute('readability') : 0;
			
			$this->dbg('Cleaning Conditionally ' . $node->tagName . ' (' . $node->getAttribute('class') . ':' . $node->getAttribute('id') . ')' . (($node->hasAttribute('readability')) ? (' with score ' . $node->getAttribute('readability')) : ''));

			if ($weight + $contentScore < 0) {
				$node->remove();
				continue;
			}
			$innerText = $this->getInnerText($node);
			if (substr_count($innerText, ',') < 10) {
				/**
				* If there are not very many commas, and the number of
				* non-paragraph elements is more than paragraphs or other ominous signs, remove the element.
				**/
				$p      = $node->getElementsByTagName('p')->length;
				$img    = $node->getElementsByTagName('img')->length;
				$li     = $node->getElementsByTagName('li')->length-100;
				$input  = $node->getElementsByTagName('input')->length;
				$a 		= $node->getElementsByTagName('a')->length;

				$embedCount = 0;
				foreach (array('embed', 'iframe') as $embedTag) {
					foreach ($node->getElementsByTagName($embedTag) as $embed) {
						if (preg_match($this->regexps['video'], (string)$embed->getAttribute('src'))) {
							$embedCount++; 
						}
					}
				}

				$linkDensity   = $this->getLinkDensity($node, $innerText);
				$contentLength = strlen($innerText);
				$toRemove      = false;

				if ($this->lightClean) {
					$this->dbg('Light clean...');
					if ( ($img > $p) && ($img > 4) ) {
						$this->dbg(' more than 4 images and more image elements than paragraph elements');
						$toRemove = true;
					} else if ($li > $p && $tag != 'ul' && $tag != 'ol') {
						$this->dbg(' too many <li> elements, and parent is not <ul> or <ol>');
						$toRemove = true;
					} else if ( $input > floor($p/3) ) {
						$this->dbg(' too many <input> elements');
						$toRemove = true; 
					} else if ($contentLength < 10 && ($embedCount === 0 && ($img === 0 || $img > 2))) {
						$this->dbg(' content length less than 10 chars, 0 embeds and either 0 images or more than 2 images');
						$toRemove = true;
					} else if($weight < 25 && $linkDensity > 0.2) {
						$this->dbg(' weight smaller than 25 and link density above 0.2');
						$toRemove = true;
					} else if($a > 2 && ($weight >= 25 && $linkDensity > 0.5)) {
						$this->dbg(' more than 2 links and weight above 25 but link density greater than 0.5');
						$toRemove = true;
					} else if($embedCount > 3) {
						$this->dbg(' more than 3 embeds');
						$toRemove = true;
					}
				} else {
					$this->dbg('Standard clean...');
					if ( $img > $p ) {
						$this->dbg(' more image elements than paragraph elements');
						$toRemove = true;
					} else if ($li > $p && $tag != 'ul' && $tag != 'ol') {
						$this->dbg(' too many <li> elements, and parent is not <ul> or <ol>');
						$toRemove = true;
					} else if ( $input > floor($p/3) ) {
						$this->dbg(' too many <input> elements');
						$toRemove = true; 
					} else if ($contentLength < 25 && ($img === 0 || $img > 2) ) {
						$this->dbg(' content length less than 25 chars and 0 images, or more than 2 images');
						$toRemove = true;
					} else if($weight < 25 && $linkDensity > 0.2) {
						$this->dbg(' weight smaller than 25 and link density above 0.2');
						$toRemove = true;
					} else if($weight >= 25 && $linkDensity > 0.5) {
						$this->dbg(' weight above 25 but link density greater than 0.5');
						$toRemove = true;
					} else if(($embedCount == 1 && $contentLength < 75) || $embedCount > 1) {
						$this->dbg(' 1 embed and content length smaller than 75 chars, or more than one embed');
						$toRemove = true;
					}
				}

				if ($toRemove) {
					$node->remove();
				}
			}
		}
	}

	/**
	* Clean out spurious headers from an Element. Checks things like classnames and link density.
	*
	* @param Dom\Element $e
	* @return void
	*/
	public function cleanHeaders($e) {
		for ($headerIndex = 1; $headerIndex < 3; $headerIndex++) {
			foreach (array_reverse(iterator_to_array($e->getElementsByTagName('h' . $headerIndex))) as $header) {
				if ($this->getClassWeight($header) < 0 || $this->getLinkDensity($header) > 0.33) {
					$header->remove();
				}
			}
		}
	}

	public function flagIsActive($flag) {
		return ($this->flags & $flag) > 0;
	}
	
	public function addFlag($flag) {
		$this->flags = $this->flags | $flag;
	}
	
	public function removeFlag($flag) {
		$this->flags = $this->flags & ~$flag;
	}
}
