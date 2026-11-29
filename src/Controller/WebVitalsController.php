<?php

declare(strict_types=1);

namespace Nebrix\Controller;

use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Performance\RealUserMonitoring;
use Nebrix\Performance\WebVitals;
use Nebrix\Security\RateLimiter;

/**
 * POST /rum – Web Vitals beacons of rum.js (navigator.sendBeacon).
 *
 * Accepts one small JSON object per page view {p: page type, lcp, cls,
 * inp, fid, ttfb}, adds it to the daily histograms and keeps nothing else:
 * no address, user, cookie or URL is stored. Without CSRF token (beacons
 * cannot send one; nothing of a user is changed), but only from this
 * origin, rate-limited per client network and in total, and bots are
 * ignored. Answers 204 (also for ignored beacons), 400 for malformed and
 * 429 for too many beacons.
 */
final class WebVitalsController extends Controller
{
    private const MAX_BODY = 1024;

    /** Beacons per client network and 10 minutes / in total per minute. */
    private const PER_NETWORK = 60;

    private const TOTAL_PER_MINUTE = 3000;

    public function __construct(
        private readonly WebVitals $vitals,
        private readonly RealUserMonitoring $rum,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function store(Request $request): Response
    {
        if (!$this->sameOrigin($request)) {
            return new Response('', 403);
        }
        if (RealUserMonitoring::isBot($request->userAgent())) {
            return new Response('', 204);
        }
        $body = $request->body();
        if ($body === '' || strlen($body) > self::MAX_BODY) {
            return new Response('', 400);
        }
        if (!$this->limiter->attempt('rum:' . RateLimiter::network($request->clientIp()), self::PER_NETWORK, 600)
            || !$this->limiter->attempt('rum:total', self::TOTAL_PER_MINUTE, 60)) {
            return new Response('', 429, ['Retry-After' => '600']);
        }
        try {
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new Response('', 400);
        }
        if (!is_array($data) || !is_string($data['p'] ?? null) || strlen($data['p']) > 120) {
            return new Response('', 400);
        }
        $values = [];
        foreach (array_keys(WebVitals::METRICS) as $metric) {
            if (!array_key_exists($metric, $data)) {
                continue;
            }
            if (!is_int($data[$metric]) || $data[$metric] < 0) {
                return new Response('', 400);
            }
            $values[$metric] = $data[$metric];
        }
        if ($values === [] || array_diff(array_keys($data), ['p', ...array_keys(WebVitals::METRICS)]) !== []) {
            return new Response('', 400);
        }
        // Only page types of measured pages (signed in or not: the session decides, nothing of it is stored).
        if ($this->rum->acceptedPage($data['p'], $request->attribute('user') !== null) !== null) {
            $this->vitals->record($data['p'], $values);
        }

        return new Response('', 204);
    }

    /** The beacon comes from a page of this installation (when the browser names the origin). */
    private function sameOrigin(Request $request): bool
    {
        $origin = $request->header('Origin');
        if ($origin === null || $origin === '') {
            return true;
        }
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $expected = strtolower((string) parse_url($this->container->get(\Nebrix\Core\Config::class)->string('app.url'), PHP_URL_HOST));

        return $host !== '' && ($host === $expected || $host === strtolower(explode(':', $request->header('Host') ?? '')[0]));
    }
}
