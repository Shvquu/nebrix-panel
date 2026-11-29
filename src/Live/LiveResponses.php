<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Auth\User;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\RateLimiter;
use Nebrix\Settings\SettingsRepository;

/**
 * HTTP responses of the live status: the server-sent events stream and the
 * JSON snapshot of the polling fallback, for a scope the controller has
 * authorized (customer: own and shared services; staff: one service).
 *
 * Every open stream holds a PHP worker, so streams are limited: stream
 * starts per user and per client network and minute (rate limiter), one
 * slot per tab, tabs per user and open streams in total (StreamSlots).
 * Refused streams get 429 and the page polls instead.
 */
class LiveResponses
{
    /** Stream starts per client network = this factor × the starts per user. */
    public const NETWORK_FACTOR = 5;

    public function __construct(
        private readonly LiveStatus $status,
        private readonly StreamSlots $slots,
        private readonly LiveStream $stream,
        private readonly SettingsRepository $settings,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function stream(Request $request, User $user, LiveScope $scope): Response
    {
        if (!$this->settings->bool('live.sse_enabled')) {
            // 204 tells EventSource not to reconnect; the page polls instead.
            return new Response('', 204);
        }
        $tab = $request->query('tab');
        if (!is_string($tab) || preg_match(StreamSlots::TAB_PATTERN, $tab) !== 1) {
            return Response::text('Invalid tab.', 400);
        }
        $seconds = max(5, min(55, $this->settings->int('live.stream_seconds')));
        $maxPerUser = max(1, $this->settings->int('live.max_streams_per_user'));
        // Stream starts (connects, reconnects, reloads) per user and per client network.
        $starts = self::startsPerMinute($maxPerUser, $seconds);
        if (!$this->limiter->attempt('live-stream:' . $user->id, $starts, 60)
            || !$this->limiter->attempt('live-stream-net:' . RateLimiter::network($request->clientIp()), $starts * self::NETWORK_FACTOR, 60)) {
            return self::refused('Too many live stream requests.', 60);
        }
        $slot = $this->slots->acquire($user->id, $tab, $maxPerUser, $seconds + 15, max(1, $this->settings->int('live.max_streams_total')));
        $token = $slot['token'];
        if ($token === null) {
            return match ($slot['refused']) {
                StreamSlots::REFUSED_RECENT => self::refused('This tab has just opened a live stream.', StreamSlots::TAKEOVER_AFTER_SECONDS),
                StreamSlots::REFUSED_TABS => self::refused('Too many open live streams.', $seconds),
                default => self::refused('The live status is busy.', 30),
            };
        }

        $stream = $this->stream;
        $slot = ['user' => $user->id, 'tab' => $tab, 'token' => $token];

        return Response::stream(static function (\Closure $write) use ($stream, $scope, $slot, $seconds): void {
            // Each stream holds this worker for at most $seconds; the session was saved before.
            @set_time_limit($seconds + 15);
            $stream->run($scope, $slot, $seconds, $write);
        }, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-store',
            // nginx: do not buffer the stream.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Stream starts allowed per user and minute: every tab may reconnect
     * after each stream (plus one reload), at least 10. The client network
     * (IPv4 address / IPv6 /64) gets NETWORK_FACTOR times as many.
     */
    public static function startsPerMinute(int $maxPerUser, int $streamSeconds): int
    {
        return max(10, max(1, $maxPerUser) * ((int) ceil(60 / max(5, $streamSeconds)) + 1));
    }

    /** Refused streams: EventSource stops and live.js polls instead. */
    private static function refused(string $reason, int $retryAfter): Response
    {
        return Response::text($reason, 429)->setHeader('Retry-After', (string) max(1, $retryAfter));
    }

    public function snapshot(User $user, LiveScope $scope): Response
    {
        if (!$this->limiter->attempt('live-poll:' . $user->id, 30, 60)) {
            return Response::json(['error' => 'too_many_requests'], 429);
        }

        return Response::json([
            'services' => array_values($this->status->snapshot($scope)['services']),
            'poll_seconds' => max(10, $this->settings->int('live.poll_seconds')),
        ]);
    }
}
