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
            $response = (new HumbleHttpAgent(['timeout' => 5]))->get($url);
        } finally {
            SafeHttpUrl::$testHostIpMap = null;
        }
        $this->assertIsArray($response);
        $this->assertStringContainsString(
            'xn--bcher-kva.example:' . FTR_FIXTURE_PORT . ' /request-line/caf%C3%A9?q=%E6%97%A5%E6%9C%AC',
            $response['body']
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
        $source = file_get_contents(FTR_APP_DIR . '/makefulltextfeed.php');
        $this->assertSame(1, preg_match('/^function url_contains\(.*?^\}/ms', $source, $m));
        $contains = eval('namespace InternationalUrlFetchTest; use Uri; ' . $m[0] . ' return url_contains(...);');
        $this->assertTrue($contains('http://xn--bcher-kva.example/x', 'Bücher.example'));
        $this->assertTrue($contains('http://example.com/caf%C3%A9/x', 'example.com/café'));
        $this->assertTrue($contains('http://WWW.example.com/x', 'www.example.com'));
        $this->assertFalse($contains('http://bcher.example/x', 'bücher.example'));
    }
}
