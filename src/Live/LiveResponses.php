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
 */
class LiveResponses
{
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
        $token = $this->slots->acquire($user->id, $tab, $this->settings->int('live.max_streams_per_user'), $seconds + 15);
        if ($token === null) {
            return Response::text('Too many open live streams.', 429);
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
