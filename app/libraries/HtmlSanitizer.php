<?php
declare(strict_types=1);

/**
 * Parsing and serialization of HTML: the one parser entry point of the application, and the XSS filter.
 *
 * Written for this fork (AGPL-3.0, like the application).
 *
 * parse() turns a page into a Dom\HTMLDocument whose elements are in no namespace (Dom\HTML_NO_DEFAULT_NS),
 * so that the XPath expressions of the site rules (//div[@class='x']) match without a namespace prefix.
 * Readability, the content extractor, HtmlToText and this class all work on that one kind of tree.
 *
 * toHtml() serializes a node by copying it into a new document, in the HTML namespace, and returning that
 * copy's innerHTML: elements in no namespace have no HTML serialization rules (void elements, raw text),
 * so the copy is what makes the output HTML5. The copy walks the tree with an explicit stack, so any depth
 * works. With $safe it is an allowlist, which is the XSS filter:
 * - only the elements in ELEMENTS are kept. Those in DROP go with everything in them (scripts, styles,
 *   raw text, embedded and foreign content, form controls, metadata); any other element is replaced by its
 *   content. Comments go too.
 * - only the attributes in ATTRIBUTES are kept, and a URL only if it is relative or has one of the schemes
 *   in SCHEMES, as a browser reads it. srcset keeps only absolute http(s) candidates (Srcset::sanitize()).
 * The output has no element whose content a browser parses differently from the rest (raw text, foreign
 * content, comments), which is what mutation XSS needs.
 * Without $safe everything is copied (the xss=0 output), except attributes whose names the DOM rejects.
 */
final class HtmlSanitizer
{
	private const HTML_NS = 'http://www.w3.org/1999/xhtml';
	/** As in Chrome and Safari. */
	private const MAX_DEPTH = 512;

	/** Elements kept by the XSS filter. */
	private const ELEMENTS = array(
		'a'=>1, 'abbr'=>1, 'address'=>1, 'article'=>1, 'aside'=>1, 'audio'=>1, 'b'=>1, 'bdi'=>1, 'bdo'=>1,
		'blockquote'=>1, 'br'=>1, 'caption'=>1, 'cite'=>1, 'code'=>1, 'col'=>1, 'colgroup'=>1, 'data'=>1,
		'dd'=>1, 'del'=>1, 'details'=>1, 'dfn'=>1, 'div'=>1, 'dl'=>1, 'dt'=>1, 'em'=>1, 'figcaption'=>1,
		'figure'=>1, 'footer'=>1, 'h1'=>1, 'h2'=>1, 'h3'=>1, 'h4'=>1, 'h5'=>1, 'h6'=>1, 'header'=>1,
		'hgroup'=>1, 'hr'=>1, 'i'=>1, 'img'=>1, 'ins'=>1, 'kbd'=>1, 'li'=>1, 'main'=>1, 'mark'=>1, 'nav'=>1,
		'ol'=>1, 'p'=>1, 'picture'=>1, 'pre'=>1, 'q'=>1, 'rp'=>1, 'rt'=>1, 'ruby'=>1, 's'=>1, 'samp'=>1,
		'section'=>1, 'small'=>1, 'source'=>1, 'span'=>1, 'strong'=>1, 'sub'=>1, 'summary'=>1, 'sup'=>1,
		'table'=>1, 'tbody'=>1, 'td'=>1, 'tfoot'=>1, 'th'=>1, 'thead'=>1, 'time'=>1, 'tr'=>1, 'track'=>1,
		'u'=>1, 'ul'=>1, 'var'=>1, 'video'=>1, 'wbr'=>1,
	);

	/**
	 * Elements the XSS filter removes with their content: their text is code, styles or form values, or
	 * would be parsed again differently (raw text, SVG and MathML), and the rest is embedded or metadata.
	 * marquee and button are here because unwrapping them could nest paragraphs or list items in a way that
	 * parsing the output again would change.
	 */
	private const DROP = array(
		'applet'=>1, 'base'=>1, 'basefont'=>1, 'bgsound'=>1, 'button'=>1, 'canvas'=>1, 'datalist'=>1,
		'embed'=>1, 'fencedframe'=>1, 'frame'=>1, 'frameset'=>1, 'head'=>1, 'iframe'=>1, 'input'=>1,
		'keygen'=>1, 'link'=>1, 'map'=>1, 'marquee'=>1, 'math'=>1, 'meta'=>1, 'noembed'=>1, 'noframes'=>1,
		'object'=>1, 'optgroup'=>1, 'option'=>1, 'param'=>1, 'plaintext'=>1, 'portal'=>1, 'script'=>1,
		'select'=>1, 'style'=>1, 'svg'=>1, 'template'=>1, 'textarea'=>1, 'title'=>1, 'xmp'=>1,
	);

	/** Attributes kept by the XSS filter: on any kept element, or on the elements listed. */
	private const ATTRIBUTES = array(
		'abbr'=>1, 'align'=>1, 'alt'=>1, 'border'=>1, 'cite'=>1, 'class'=>1, 'colspan'=>1, 'controls'=>1,
		'datetime'=>1, 'default'=>1, 'dir'=>1, 'headers'=>1, 'height'=>1, 'href'=>1, 'hreflang'=>1, 'id'=>1,
		'kind'=>1, 'label'=>1, 'lang'=>1, 'loop'=>1, 'media'=>1, 'muted'=>1, 'name'=>array('a'=>1),
		'open'=>1, 'poster'=>1, 'preload'=>1, 'rel'=>array('a'=>1), 'reversed'=>1, 'rowspan'=>1, 'scope'=>1,
		'sizes'=>1, 'span'=>1, 'src'=>1, 'srclang'=>1, 'srcset'=>1, 'start'=>1, 'summary'=>1, 'title'=>1,
		'type'=>1, 'valign'=>1, 'value'=>1, 'width'=>1,
	);

	/** URL attributes and the schemes they may have. A relative URL is kept. */
	private const SCHEMES = array(
		'href' => array('http', 'https', 'mailto'),
		'src' => array('http', 'https'),
		'cite' => array('http', 'https'),
		'poster' => array('http', 'https'),
	);

	/** Parse an HTML document, or a fragment (which ends up in its <body>), from UTF-8. */
	public static function parse(string $html): Dom\HTMLDocument
	{
		// The encoding is given, so that a <meta charset> in a page already converted to UTF-8 is ignored.
		$doc = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR | Dom\HTML_NO_DEFAULT_NS, 'UTF-8');
		self::limitDepth($doc);
		return $doc;
	}

	/**
	 * Puts elements nested more deeply than MAX_DEPTH next to the one they are in, as browsers do. PHP copies and
	 * removes nodes recursively, which overflows its stack at some ten thousand levels and ends the process.
	 */
	private static function limitDepth(Dom\HTMLDocument $doc): void
	{
		$element = $doc->documentElement;
		$depth = 1;
		while ($element !== null) {
			if ($depth === self::MAX_DEPTH) {
				self::moveElementsOut($element);
			}
			if ($element->firstElementChild !== null) {
				$element = $element->firstElementChild;
				$depth++;
				continue;
			}
			while ($element !== null && $element->nextElementSibling === null) {
				$element = $element->parentElement;
				$depth--;
			}
			$element = $element?->nextElementSibling;
		}
	}

	/** Moves the first element in $element, and all that follows it there, to after $element: the text stays in order. */
	private static function moveElementsOut(Dom\Element $element): void
	{
		$after = $element->nextSibling;
		for ($node = $element->firstElementChild; $node !== null; $node = $next) {
			$next = $node->nextSibling;
			$element->parentNode?->insertBefore($node, $after);
		}
	}

	/** The <body> of a document from parse(), or its root element if it has none. */
	public static function body(Dom\Document $doc): ?Dom\Element
	{
		return $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;
	}

	/** An HTML fragment through the XSS filter. */
	public static function clean(string $html): string
	{
		if (trim($html) === '') return '';
		$body = self::body(self::parse($html));
		return $body === null ? '' : self::toHtml($body, true, true);
	}

	/**
	 * HTML5 serialization of $node, or of its children only if $inner; filtered for XSS if $safe (see above).
	 */
	public static function toHtml(Dom\Node $node, bool $safe = true, bool $inner = false): string
	{
		$out = Dom\HTMLDocument::createEmpty();
		$root = $out->createElement('body');
		$stack = array();
		if ($inner) {
			for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) $stack[] = array($child, $root);
		} else {
			$stack[] = array($node, $root);
		}
		while ($stack) {
			list($src, $parent) = array_pop($stack);
			if ($src instanceof Dom\Text) {
				$parent->appendChild($out->createTextNode($src->data));
			} elseif ($src instanceof Dom\Comment && !$safe) {
				$parent->appendChild($out->createComment($src->data));
			}
			$into = $src instanceof Dom\Element ? ($safe ? self::safeCopy($src, $out, $parent) : self::copy($src, $out, $parent)) : null;
			for ($child = $into === null ? null : $src->lastChild; $child !== null; $child = $child->previousSibling) $stack[] = array($child, $into);
		}
		return $root->innerHTML;
	}

	/**
	 * $text without HTML tags, for titles and other plain text that a reader may show as HTML. strip_tags() also
	 * drops everything after a < that is no tag. This keeps such a < ("I <3 PHP"): see breakTags().
	 */
	public static function stripTags(string $text): string
	{
		return self::breakTags((string)preg_replace('~<[a-z/!?](?:"[^"]*"|\'[^\']*\'|[^"\'<>])*+>~i', '', $text));
	}

	/**
	 * $text with a space after each < where it, or what is left once control characters are removed, could be read
	 * as a tag ("if x <y", "the <div> element"), for plain text that a reader may show as HTML.
	 */
	public static function breakTags(string $text): string
	{
		return (string)preg_replace('/<(?![ \t\r\n0-9<=])/', '< ', $text);
	}

	/** Copies $src (without children) into $parent. @return Dom\Element where its children go */
	private static function copy(Dom\Element $src, Dom\HTMLDocument $out, Dom\Element $parent): Dom\Element
	{
		$ns = $src->namespaceURI;
		try {
			$el = ($ns === null || $ns === self::HTML_NS) ? $out->createElement($src->localName) : $out->createElementNS($ns, $src->nodeName);
		} catch (DOMException $e) {
			return $parent; // a name the parser accepts but the DOM does not: keep the content
		}
		foreach ($src->attributes as $attr) {
			try {
				$el->setAttribute($attr->name, $attr->value);
			} catch (DOMException $e) {
				// likewise for attributes, e.g. <p "x">
			}
		}
		$parent->appendChild($el);
		return $el;
	}

	/** Copies $src (without children) into $parent if the allowlist keeps it. @return Dom\Element|null where its children go, null to drop them */
	private static function safeCopy(Dom\Element $src, Dom\HTMLDocument $out, Dom\Element $parent): ?Dom\Element
	{
		$ns = $src->namespaceURI;
		$name = strtolower($src->localName);
		if (($ns !== null && $ns !== self::HTML_NS) || isset(self::DROP[$name])) return null;
		if (!isset(self::ELEMENTS[$name])) return $parent;
		$el = $out->createElement($name);
		$dropSizes = false;
		foreach ($src->attributes as $attr) {
			$an = strtolower($attr->name);
			$allowed = self::ATTRIBUTES[$an] ?? null;
			if ($allowed === null || (is_array($allowed) && !isset($allowed[$name]))) continue;
			$value = $attr->value;
			if (isset(self::SCHEMES[$an]) && !self::allowedUrl($value, self::SCHEMES[$an])) continue;
			if ($an === 'srcset' && ($value = Srcset::sanitize($value)) === '') {
				$dropSizes = true;
				continue;
			}
			$el->setAttribute($an, $value);
		}
		if ($dropSizes) $el->removeAttribute('sizes');
		$parent->appendChild($el);
		return $el;
	}

	/**
	 * True if $url is relative or has one of $schemes, as a browser's URL parser reads it.
	 *
	 * @param list<string> $schemes
	 */
	private static function allowedUrl(string $url, array $schemes): bool
	{
		// The URL parser ignores leading and trailing C0 controls and spaces, and removes tabs and newlines.
		$url = str_replace(array("\t", "\n", "\r"), '', trim($url, "\x00..\x20"));
		// No legitimate URL has another control character in it: drop it rather than guess how it is read.
		if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1) return false;
		if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $m) !== 1) return true;
		return in_array(strtolower($m[1]), $schemes, true);
	}
}
