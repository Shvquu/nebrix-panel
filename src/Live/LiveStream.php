<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The server-sent events loop: every tick one database query (LiveStatus),
 * an event with the services whose state changed since the last event, a
 * heartbeat comment when nothing was sent for a while. The stream ends
 * after its lifetime (the browser reconnects after the "retry" delay),
 * when the client has gone or when a newer stream of the same tab took the
 * slot over.
 *
 * Events: "services" with {"services": [...]} (the first event lists all
 * services in the scope).
 */
class LiveStream
{
    public const HEARTBEAT_SECONDS = 10;

    /** @var Closure(int): void */
    private Closure $sleep;

    /** @var Closure(): float */
    private Closure $time;

    public function __construct(
        private readonly LiveStatus $status,
        private readonly StreamSlots $slots,
        private readonly LoggerInterface $logger,
    ) {
        $this->sleep = static function (int $microseconds): void {
            usleep($microseconds);
        };
        $this->time = static fn (): float => microtime(true);
    }

    /**
     * A copy with another time source (tests pass a fake clock and a no-op sleep).
     *
     * @param Closure(int): void $sleep microseconds
     * @param Closure(): float $time seconds
     */
    public function withTiming(Closure $sleep, Closure $time): self
    {
        $copy = clone $this;
        $copy->sleep = $sleep;
        $copy->time = $time;

        return $copy;
    }

    /**
     * @param array{user: int, tab: string, token: string}|null $slot released at the end
     * @param Closure(string): bool $write sends a chunk; false once the client has gone
     */
    public function run(LiveScope $scope, ?array $slot, int $seconds, Closure $write, int $tickMilliseconds = 2000, int $retryMilliseconds = 3000): void
    {
        $started = ($this->time)();
        $deadline = $started + max(1, $seconds);
        $lastWrite = $started;
        /** @var array<int, string> $sent fingerprint per service */
        $sent = [];

        try {
            if (!$write('retry: ' . max(500, $retryMilliseconds) . "\n\n")) {
                return;
            }
            while (true) {
                $snapshot = $this->status->snapshot($scope, $slot);
                if (!$snapshot['slot_owned']) {
                    // A newer stream of this tab took over (e.g. after a reconnect).
                    return;
                }

                $changed = [];
                foreach ($snapshot['services'] as $id => $payload) {
                    $fingerprint = json_encode($payload, JSON_THROW_ON_ERROR);
                    if (($sent[$id] ?? null) !== $fingerprint) {
                        $sent[$id] = $fingerprint;
                        $changed[] = $payload;
                    }
                }

                $now = ($this->time)();
                if ($changed !== []) {
                    $alive = $write(self::event('services', ['services' => $changed]));
                    $lastWrite = $now;
                } elseif ($now - $lastWrite >= self::HEARTBEAT_SECONDS) {
                    $alive = $write(": ping\n\n");
                    $lastWrite = $now;
                } else {
                    $alive = true;
                }
                if (!$alive || $now + $tickMilliseconds / 1000 >= $deadline) {
                    return;
                }
                ($this->sleep)($tickMilliseconds * 1000);
            }
        } catch (Throwable $exception) {
            // The stream ends; the browser reconnects (or falls back to polling).
            $this->logger->warning('Live status stream failed', ['message' => $exception->getMessage()]);
        } finally {
            if ($slot !== null) {
                try {
                    $this->slots->release($slot['user'], $slot['tab'], $slot['token']);
                } catch (Throwable $exception) {
                    $this->logger->warning('Live stream slot could not be released', ['message' => $exception->getMessage()]);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function event(string $name, array $data): string
    {
        return 'event: ' . $name . "\ndata: " . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    }
}
