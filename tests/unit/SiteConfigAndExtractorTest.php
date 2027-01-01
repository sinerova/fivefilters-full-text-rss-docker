<?php

use PHPUnit\Framework\TestCase;

/** Merging of site rules, and extraction by them in edge cases. */
final class SiteConfigAndExtractorTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/ftrsce-' . bin2hex(random_bytes(4));
        mkdir("$this->folder/custom", 0777, true);
        mkdir("$this->folder/standard");
    }

    protected function tearDown(): void
    {
        foreach (['custom', 'standard'] as $name) {
            array_map(unlink(...), array_merge(glob("$this->folder/$name/*.txt"), glob("$this->folder/$name/.*.txt")));
            rmdir("$this->folder/$name");
        }
        rmdir($this->folder);
    }

    /** @param array<string, string> $files rules by file, such as custom/example.org */
    private function configs(array $files, array $fingerprints = []): SiteConfigs
    {
        foreach ($files as $file => $rules) {
            file_put_contents("$this->folder/$file.txt", $rules);
        }
        return new SiteConfigs("$this->folder/custom", "$this->folder/standard", $fingerprints);
    }

    private function extract(string $rules, string $html, bool $images = true): Article
    {
        return new ContentExtractor($this->configs(['custom/site.example' => $rules]), $images)->extract($html, 'http://site.example/');
    }

    public function testCustomRulesComeBeforeTheStandardOnes(): void
    {
        $config = $this->configs([
            'custom/merge.example' => "title: //h1\nprune: no\nhttp_header(Cookie): mine\nfind_string: A\nreplace_string: B\n",
            'standard/merge.example' => "title: //h2\ntitle: //h1\nbody: //article\nprune: yes\nhttp_header(cookie): theirs\nhttp_header(referer): r\n",
        ])->forPage('http://www.Merge.example/x');
        $this->assertSame(['//h1', '//h2'], $config->all('title'), 'each once');
        $this->assertSame(['//article'], $config->all('body'));
        $this->assertFalse($config->is('prune'));
        $this->assertSame(['cookie' => 'mine', 'referer' => 'r'], $config->headers);
        $this->assertSame('B', $config->replaceStrings('A'));
    }

    public function testRulesForSubdomainsAreUsedIfThereAreNoneForTheHost(): void
    {
        $configs = $this->configs(['standard/.wild.example' => "title: //wild\n", 'standard/own.wild.example' => "title: //own\n"]);
        $title = static fn(string $url) => $configs->forPage($url)->all('title');
        $this->assertSame(['//wild'], $title('http://a.wild.example/'));
        $this->assertSame(['//own'], $title('http://own.wild.example/'));
        $this->assertSame([], $title('http://a.b.wild.example/'), 'one level only');
        $this->assertSame([], $title('http://wild.example/'));
        $this->assertSame([], $title('http://../etc/passwd'));
    }

    public function testAutodetectOnFailureNoEndsTheSearchForRules(): void
    {
        $configs = $this->configs([
            'custom/alone.example' => "title: //custom\nautodetect_on_failure: no\n",
            'standard/alone.example' => "title: //standard\n",
            'standard/global' => "title: //global\n",
        ]);
        $this->assertSame(['//custom'], $configs->forPage('http://alone.example/')->all('title'));
        $this->assertSame(['//global'], $configs->forPage('http://other.example/')->all('title'));
    }

    public function testRulesAddedForOnePageDoNotStayForTheNext(): void
    {
        $configs = $this->configs([
            'custom/reuse.example' => "find_string: A\nreplace_string: B\n",
            'standard/reuse.example' => "strip: //aside\nfind_string: C\nreplace_string: D\n",
            'standard/fingerprint.example' => "strip_id_or_class: only-for-this-cms\n",
            'standard/global' => "find_string: E\nreplace_string: F\n",
        ], ['made-with-cms' => ['hostname' => 'www.Fingerprint.example']]);
        $this->assertSame(['only-for-this-cms'], $configs->forPage('http://reuse.example/1', '<html>made-with-cms</html>')->all('strip_id_or_class'));
        for ($i = 2; $i < 5; $i++) {
            $config = $configs->forPage("http://reuse.example/$i", '<html></html>');
            $this->assertSame([], $config->all('strip_id_or_class'), 'a page without the fingerprint');
            $this->assertSame(['A', 'C', 'E'], $config->all('find_string'), 'each rule once');
            $this->assertSame(['B', 'D', 'F'], $config->all('replace_string'));
        }
    }

    public function testRulesAreParsed(): void
    {
        $config = SiteConfig::parse("# title: //comment\n\n title : //h1 \nstrip_attr: //img/@srcset\nsingle_page_link: //a\nif_page_contains: //b\n"
            . "replace_string(x): y\nreplace_string(\"a:b\"): \"c:d\"\nhttp_header(User-Agent): Me: 1\nautodetect_on_failure: nope\nskip_json_ld: yes\nunknown: x\nno colon\n");
        $this->assertSame(['//h1'], $config->all('title'));
        $this->assertSame(['//img/@srcset'], $config->all('strip'));
        $this->assertSame(['//a' => '//b'], $config->conditions);
        $this->assertSame('yy', $config->replaceStrings('xx'));
        $this->assertSame('"c:d"', $config->replaceStrings('"a:b"'), 'what is replaced can have a colon');
        $this->assertSame(['user-agent' => 'Me: 1'], $config->headers);
        $this->assertFalse($config->is('autodetect_on_failure'));
        $this->assertTrue($config->is('skip_json_ld'));
        $this->assertTrue($config->is('prune'), 'the default');
        $this->assertSame([], $config->all('unknown'));
    }

    public function testBodyWithTextOnly(): void
    {
        $article = $this->extract("title: //title\nbody: //div[@id='b']\n", '<html><head><title>Plain Title</title></head><body><div id="b">plain text only</div></body></html>');
        $this->assertSame('Plain Title', $article->title);
        $this->assertStringContainsString('plain text only', $article->body->textContent);
    }

    /** An empty <noscript> after a lazy image once made both go. */
    public function testLazyImageBeforeAnEmptyNoscriptIsKept(): void
    {
        $article = $this->extract("title: //h1\nbody: //article\nprune: no\n", '<!DOCTYPE html><html><body><article><h1>Lazy</h1>'
            . '<p>Body paragraph with lazy image.</p>'
            . '<img src="1x1.gif" data-lazy-src="http://cdn.example/real.jpg"><noscript></noscript>'
            . '</article></body></html>');
        $imgs = $article->body->getElementsByTagName('img');
        $this->assertSame(1, $imgs->length);
        $this->assertSame('http://cdn.example/real.jpg', $imgs->item(0)->getAttribute('src'));
    }

    public function testBodyThatIsAnImageIsEmptyWithoutImages(): void
    {
        $html = '<html><head><title>Pic</title></head><body><img id="hero" src="http://example.com/a.jpg"></body></html>';
        $rules = "title: //title\nbody: //img[@id='hero']\nprune: no\n";
        $this->assertSame('img', $this->extract($rules, $html)->body->localName);
        $without = $this->extract($rules, $html, false)->body;
        $this->assertSame('div', $without->localName);
        $this->assertFalse($without->hasChildNodes());
    }

    /** The pieces become part of a CSS selector. */
    public function testStripRulesCanHaveAnyCharacter(): void
    {
        $html = '<article><p>keep</p><p class="a\\b">one</p><p id="x]y">two</p><p class="\\">three</p><p class="n/ü*">four</p><p class="AD">five</p></article>';
        $body = $this->extract("body: //article\nprune: no\nstrip_id_or_class: a\\b\nstrip_id_or_class: \"x]\"\nstrip_id_or_class: \\\nstrip_id_or_class: ü*\nstrip_id_or_class: ad\nstrip_id_or_class: '\n", $html)->body;
        $this->assertSame('keepfive', $body?->textContent, 'case counts, and a rule without a name has no effect');
    }

    public function testJsonLdTypes(): void
    {
        foreach (['application/ld+json', ' Application/LD+JSON ', 'application/ld+json; charset=utf-8'] as $type) {
            $html = "<script type=\"$type\">" . '{"@type":"Article","headline":"T","author":"Ann"}</script><article>text</article>';
            $this->assertSame(['Ann'], $this->extract("body: //article\n", $html)->authors, $type);
        }
        $this->assertSame([], $this->extract("body: //article\n", str_replace($type, 'application/ld+json-backup', $html))->authors, 'another type');
    }

    /** What is found in an element that was taken out of the page is not part of the article. */
    public function testEachStepSeesThePageAsTheOneBeforeLeftIt(): void
    {
        $text = str_repeat('Some words of the article, with commas. ', 10);
        $article = $this->extract('', "<h1 class=\"instapaper_title\">Title <a rel=\"author\">Not me</a></h1><div class=\"instapaper_body\"><p>By <a rel=\"author\">Jane</a></p><p>$text</p></div>");
        $this->assertSame(['Jane'], $article->authors);
        $article = $this->extract('', "<h1 class=\"instapaper_title\" itemprop=\"articleBody\">Title</h1><div itemprop=\"articleBody\"><p>$text</p></div>");
        $this->assertStringNotContainsString('Title', (string)$article->body?->textContent);
    }

    public function testTitleThatIsATextIsTakenOutOfTheArticle(): void
    {
        $article = $this->extract("title: //span/text()\nbody: //article\nprune: no\n", '<article><span>Heading</span><p>Text</p></article>');
        $this->assertSame('Heading', $article->title);
        $this->assertSame('Text', $article->body?->textContent);
    }

    public function testOnlyMetaElementsWithContentCount(): void
    {
        $this->assertSame('es', $this->extract('', '<meta name="DC.language" content="fr"><meta name="DC.language" content="es"><meta name="DC.language">')->language);
        $this->assertSame(strtotime('2003-03-02'), $this->extract('', '<meta property="article:published_time"><meta property="article:published_time" content="2003-03-02">')->date);
    }

    public function testBodyThatIsPrunedToNothingIsDetected(): void
    {
        $text = str_repeat('Some words of the article, with commas. ', 10);
        $article = $this->extract("body: //i/b | //i/b/u\nstrip: //i\n", "<i><b><u>x</u></b></i><div itemprop=\"articleBody\"><p>$text</p></div>");
        $this->assertStringContainsString('Some words', (string)$article->body?->textContent);
    }

    public function testBodyOfManyElementsHasEachOnce(): void
    {
        $html = '<div>' . str_repeat('<p>a<span class="x">b</span></p>', 500) . '</div>';
        $body = $this->extract("body: //p | //span\nprune: no\n", $html)->body;
        $this->assertSame(str_repeat('ab', 500), $body?->textContent);
        $this->assertSame(500, $body->childNodes->length);
    }

    public function testBlankAuthorsAreNotAuthors(): void
    {
        $html = '<p class="by"> </p><p class="by"> Ann </p><a rel="author">Bob</a><article>text</article>';
        $this->assertSame(['Ann'], $this->extract("author: //p[@class='by']\n", $html)->authors);
        $this->assertSame(['Bob'], $this->extract("author: //p[1]\n", $html)->authors, 'detected');
    }

    /** A date with a semicolon after it is read wherever it is. */
    public function testDates(): void
    {
        $time = strtotime('2019-03-04T05:06:07Z');
        $this->assertSame($time, $this->extract("date: //i\n", '<i>2019-03-04T05:06:07Z;</i>')->date);
        $this->assertSame($time, $this->extract('', '<meta property="article:published_time" content="2019-03-04T05:06:07Z;">')->date);
        $this->assertSame($time, $this->extract('', '<div class="hentry"><time pubdate>2019-03-04T05:06:07Z;</time></div>')->date);
        $this->assertNull($this->extract('', '<time pubdate>2019-01-01</time><time pubdate>2019-01-02</time>')->date, 'two dates');
    }

    /** Without an obvious article, Readability takes the whole page, and its <head> with the <base> is gone. */
    public function testBaseAddressIsKnownAlsoIfThePageHasNoArticle(): void
    {
        $this->assertSame('http://site.example/sub/', $this->extract('', '<head><base href="/sub/"></head><body><img src="a.jpg">' . str_repeat('word ', 80) . '</body>')->base);
    }

    public function testInvalidRulesAreSkipped(): void
    {
        $article = $this->extract("title: //h1[\ntitle: //h1\nbody: count(//p)\nbody: //p/@class\nbody: //article\nstrip: ][\nprune: no\n", '<h1>T</h1><article><p class="c">text</p></article>');
        $this->assertSame('T', $article->title);
        $this->assertSame('text', $article->body->textContent);
    }
}
