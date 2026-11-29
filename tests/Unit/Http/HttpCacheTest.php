<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Http;

use Nebrix\Http\HttpCache;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\Csrf;
use Nebrix\Session\Session;
use PHPUnit\Framework\TestCase;

final class HttpCacheTest extends TestCase
{
    /**
     * @param array<string, string> $server
     */
    private static function conditional(string $method, array $server, ?int $lastModified = null, int $status = 200): Response
    {
        $response = new Response('body', $status, ['Cache-Control' => 'public, max-age=60', 'Content-Type' => 'text/plain', 'X-Other' => 'x']);

        return HttpCache::conditional(Request::create($method, '/x', [], [], $server), $response, '"abc"', $lastModified);
    }

    public function testEtagAndLastModifiedValidators(): void
    {
        $fresh = self::conditional('GET', []);
        self::assertSame([200, 'body', '"abc"'], [$fresh->status(), $fresh->body(), $fresh->header('ETag')]);

        $notModified = self::conditional('GET', ['HTTP_IF_NONE_MATCH' => '"abc"']);
        self::assertSame([304, ''], [$notModified->status(), $notModified->body()]);
        self::assertSame('public, max-age=60', $notModified->header('Cache-Control'));
        self::assertNull($notModified->header('X-Other'), 'Only the validator and caching headers are repeated.');
        self::assertNull($notModified->header('Content-Type'));

        self::assertSame(304, self::conditional('HEAD', ['HTTP_IF_NONE_MATCH' => '*'])->status());
        self::assertSame(304, self::conditional('GET', ['HTTP_IF_NONE_MATCH' => 'W/"abc-gzip"'])->status());
        self::assertSame(200, self::conditional('GET', ['HTTP_IF_NONE_MATCH' => '"abcd"'])->status());
        self::assertSame(200, self::conditional('POST', ['HTTP_IF_NONE_MATCH' => '"abc"'])->status(), 'Only GET and HEAD.');
        self::assertSame(404, self::conditional('GET', ['HTTP_IF_NONE_MATCH' => '"abc"'], null, 404)->status());

        $at = gmmktime(12, 0, 0, 11, 1, 2026);
        self::assertSame('Sun, 01 Nov 2026 12:00:00 GMT', self::conditional('GET', [], $at)->header('Last-Modified'));
        self::assertSame(304, self::conditional('GET', ['HTTP_IF_MODIFIED_SINCE' => 'Sun, 01 Nov 2026 12:00:00 GMT'], $at)->status());
        self::assertSame(200, self::conditional('GET', ['HTTP_IF_MODIFIED_SINCE' => 'Sun, 01 Nov 2026 11:59:59 GMT'], $at)->status());
        self::assertSame(200, self::conditional('GET', ['HTTP_IF_NONE_MATCH' => '"x"', 'HTTP_IF_MODIFIED_SINCE' => 'Sun, 01 Nov 2026 12:00:00 GMT'], $at)->status(), 'If-None-Match wins (RFC 9110).');
    }

    public function testMaskedCsrfTokens(): void
    {
        $session = new Session(Session::generateId(), [], true, null, time(), time());
        $raw = Csrf::token($session);
        $one = Csrf::masked($session);
        $two = Csrf::masked($session);
        self::assertSame(128, strlen($one));
        self::assertNotSame($one, $two);
        self::assertStringNotContainsString($raw, $one . $two);
        self::assertTrue(Csrf::validate($session, $one));
        self::assertTrue(Csrf::validate($session, $two));
        self::assertTrue(Csrf::validate($session, $raw), 'Unmasked tokens (API clients, older pages) still work.');
        self::assertFalse(Csrf::validate($session, substr($one, 0, 64) . substr($two, 64)), 'Pad and token of different masks do not match.');
        self::assertFalse(Csrf::validate($session, str_repeat('0', 128)));
        Csrf::rotate($session);
        self::assertFalse(Csrf::validate($session, $one));
    }
}
