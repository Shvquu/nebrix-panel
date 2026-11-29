<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Live\LiveScope;
use Nebrix\Live\LiveStatus;
use Nebrix\Live\LiveStream;
use Nebrix\Live\StreamSlots;
use Nebrix\Security\RateLimiter;
use Nebrix\Settings\SettingsRepository;

/**
 * Live status of the signed-in user's services (own and shared with
 * "services.view"): a server-sent events stream and a JSON snapshot for
 * browsers without streams (polling fallback).
 */
final class LiveController extends Controller
{
    public function __construct(
        private readonly LiveStatus $status,
        private readonly StreamSlots $slots,
        private readonly SettingsRepository $settings,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function stream(Request $request): Response
    {
        return $this->eventStream($request, $this->status->scopeFor($this->user($request)));
    }

    public function status(Request $request): Response
    {
        return $this->snapshot($request, $this->status->scopeFor($this->user($request)));
    }

    /**
     * Opens a stream for a scope (also used by the admin service page).
     */
    public function eventStream(Request $request, LiveScope $scope): Response
    {
        $user = $this->user($request);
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

        $stream = $this->container->get(LiveStream::class);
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
     * JSON snapshot for the polling fallback.
     */
    public function snapshot(Request $request, LiveScope $scope): Response
    {
        if (!$this->limiter->attempt('live-poll:' . $this->user($request)->id, 30, 60)) {
            return Response::json(['error' => 'too_many_requests'], 429);
        }

        return Response::json([
            'services' => array_values($this->status->snapshot($scope)['services']),
            'poll_seconds' => max(10, $this->settings->int('live.poll_seconds')),
        ]);
    }
}
