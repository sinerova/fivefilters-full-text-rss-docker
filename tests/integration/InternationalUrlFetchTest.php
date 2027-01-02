<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** An international URL reaches the server it names, with the path it names, and is matched by the URL lists. */
#[Group('integration')]
final class InternationalUrlFetchTest extends TestCase
{
    use EndpointHarness;

    public function testAgentRequestsTheHostAndPathOfTheUrl(): void
    {
        $url = 'http://bücher.example:' . FTR_FIXTURE_PORT . '/request-line/café?q=日本';
        SafeHttpUrl::$testHostIpMap = ['xn--bcher-kva.example:' . FTR_FIXTURE_PORT => ['127.0.0.1']];
        try {
            $response = new HttpClient(new Options(), new SiteConfigs('', ''))->get($url);
        } finally {
            SafeHttpUrl::$testHostIpMap = null;
        }
        $this->assertNotNull($response);
        $this->assertStringContainsString(
            'xn--bcher-kva.example:' . FTR_FIXTURE_PORT . ' /request-line/caf%C3%A9?q=%E6%97%A5%E6%9C%AC',
            $response->body
        );
    }

    public function testEndpointRequestsThePathInTheUrl(): void
    {
        $items = self::descriptions(self::render(self::fixtureUrl('/request-line/café menu'), ['accept' => 'html']));
        $this->assertSame([self::fixtureUrl('/request-line/caf%C3%A9%20menu')], array_keys($items));
        $this->assertStringContainsString(' /request-line/caf%C3%A9%20menu', reset($items));
    }

    public function testInternationalEntriesOfTheUrlListsMatch(): void
    {
        $this->assertTrue(UrlPolicy::contains('http://xn--bcher-kva.example/x', 'Bücher.example'));
        $this->assertTrue(UrlPolicy::contains('http://example.com/caf%C3%A9/x', 'example.com/café'));
        $this->assertTrue(UrlPolicy::contains('http://WWW.example.com/x', 'www.example.com'));
        $this->assertFalse(UrlPolicy::contains('http://bcher.example/x', 'bücher.example'));
    }
}
