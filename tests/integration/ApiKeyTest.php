<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** API keys: the redirect that hides the key, key_redirect=0, and what other key holders get from the cache. */
#[Group('integration')]
final class ApiKeyTest extends TestCase
{
    use EndpointHarness {
        setUpBeforeClass as private stageApplication;
    }

    public static function setUpBeforeClass(): void
    {
        self::stageApplication();
        // debug: the CLI has no response headers, but the debug output names the redirect
        file_put_contents(self::$staged . '/custom_config.php', "\n" . '$options->api_keys = array(1 => "first-key", 2 => "second-key");'
            . '$options->key_required = true; $options->debug = true;' . "\n", FILE_APPEND);
    }

    /** The URL a request with a key is redirected to. */
    private static function redirect(string $url, array $params): string
    {
        $out = self::render($url, $params + ['debug' => '1']);
        self::assertSame(1, preg_match('/^\* Location: (.*)$/m', $out, $m), $out);
        return $m[1];
    }

    private static function selfLink(string $xml): string
    {
        $rss = simplexml_load_string($xml);
        self::assertNotFalse($rss, $xml);
        foreach ($rss->channel->children('http://www.w3.org/2005/Atom')->link as $link) {
            if ((string)$link->attributes()->rel === 'self') {
                return (string)$link->attributes()->href;
            }
        }
        self::fail('no self link');
    }

    /** @return array<string, array{string}> */
    public static function urls(): array
    {
        return [
            'http://' => [self::fixtureUrl('/feed.xml')],
            'HTTP://' => ['HTTP' . substr(self::fixtureUrl('/feed.xml'), 4)],
            'with a query' => [self::fixtureUrl('/feed.xml?a=1&b=2')],
        ];
    }

    #[DataProvider('urls')]
    public function testRedirectIsRelativeHidesTheKeyAndWorks(string $url): void
    {
        $location = self::redirect($url, ['key' => 'first-key', 'max' => '2', 'links' => 'remove']);
        $this->assertStringStartsWith('makefulltextfeed.php?', $location, 'relative to the address the client used');
        $this->assertStringNotContainsString('first-key', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame('1', $params['key']);
        $this->assertSame('2', $params['max']);
        $this->assertSame('remove', $params['links']);
        $target = $params['url'];
        unset($params['url'], $params['debug']);
        $this->assertStringContainsString('<rss', self::render($target, $params));
    }

    public function testKeyRedirectZeroIsAnsweredWithoutARedirect(): void
    {
        $out = self::render(self::fixtureUrl('/feed.xml'), ['key' => 'second-key', 'key_redirect' => '0']);
        $this->assertStringContainsString('<rss', $out);
        $this->assertStringNotContainsString('second-key', $out);
    }

    public function testWrongKeysAreRefused(): void
    {
        $url = self::fixtureUrl('/feed.xml');
        $hash = sha1('first-key' . $url);
        foreach ([[], ['key' => 'x'], ['key' => 'x', 'key_redirect' => '0'], ['key' => '1'], ['key' => '1', 'hash' => 'x'], ['key' => '2', 'hash' => $hash]] as $params) {
            $this->assertSame('A valid key must be supplied', self::render($url, $params), json_encode($params));
        }
    }

    public function testCachedFeedDoesNotNameAnotherKey(): void
    {
        $url = self::fixtureUrl('/feed.xml');
        foreach ([1 => 'first-key', 2 => 'second-key'] as $index => $key) {
            $hash = sha1($key . $url);
            foreach (['miss', 'hit'] as $case) {
                $self = self::selfLink(self::render($url, ['key' => (string)$index, 'hash' => $hash]));
                $this->assertStringContainsString("&key=$index&hash=$hash", $self, "key $index, $case");
            }
        }
    }
}
