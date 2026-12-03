<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Auth;

use Nebrix\Auth\UserAgentSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Device summaries of the security page (sessions, sign-in history).
 */
final class UserAgentSummaryTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, string|null, string|null, string}>
     */
    public static function agents(): iterable
    {
        yield 'Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome', 'Windows', 'desktop'];
        yield 'Edge on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.0.0', 'Edge', 'macOS', 'desktop'];
        yield 'Firefox on Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0', 'Firefox', 'Linux', 'desktop'];
        yield 'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari', 'iPhone', 'mobile'];
        yield 'Safari on iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari', 'iPad', 'tablet'];
        yield 'Chrome on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/126.0.6478.108 Mobile/15E148 Safari/604.1', 'Chrome', 'iPhone', 'mobile'];
        yield 'Samsung Internet on Android phone' => ['Mozilla/5.0 (Linux; Android 14; SAMSUNG SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36', 'Samsung Internet', 'Android', 'mobile'];
        yield 'Chrome on Android tablet' => ['Mozilla/5.0 (Linux; Android 13; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36', 'Chrome', 'Android', 'tablet'];
        yield 'Opera on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36 OPR/111.0.0.0', 'Opera', 'Windows', 'desktop'];
        yield 'Safari on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15', 'Safari', 'macOS', 'desktop'];
        yield 'Internet Explorer' => ['Mozilla/5.0 (Windows NT 6.1; Trident/7.0; rv:11.0) like Gecko', 'Internet Explorer', 'Windows', 'desktop'];
        yield 'Headless Chrome on Linux' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/126.0.0.0 Safari/537.36', 'Chrome', 'Linux', 'desktop'];
        yield 'ChromeOS' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36', 'Chrome', 'ChromeOS', 'desktop'];
        yield 'curl' => ['curl/8.5.0', null, null, 'bot'];
        yield 'Googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', null, null, 'bot'];
        yield 'test client' => ['NebrixTest/1.0', null, null, 'bot'];
        yield 'unknown' => ['SomethingElse/1.0', null, null, 'unknown'];
        yield 'empty' => ['', null, null, 'unknown'];
        yield 'null' => [null, null, null, 'unknown'];
        yield 'os only' => ['Mozilla/5.0 (Windows NT 10.0) Custom', null, 'Windows', 'desktop'];
    }

    #[DataProvider('agents')]
    public function testSummaries(?string $userAgent, ?string $browser, ?string $os, string $kind): void
    {
        self::assertSame(['browser' => $browser, 'os' => $os, 'kind' => $kind], UserAgentSummary::describe($userAgent));
    }

    public function testOversizedInputIsHandledWithoutErrors(): void
    {
        $summary = UserAgentSummary::describe(str_repeat('Mozilla/5.0 (Windows NT 10.0) Chrome/1.0 ', 500) . '<script>');
        self::assertSame('Chrome', $summary['browser']);
        self::assertSame('Windows', $summary['os']);
    }
}
