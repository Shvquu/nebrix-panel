<?php

declare(strict_types=1);

namespace Nebrix\Live;

use DateTimeImmutable;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Last known power state of a service as seen by the panel
 * (nx_service_live_state). It is recorded where the panel learns it anyway
 * – the live status read by the service pages, power actions and the game
 * server console relay – so the live stream can show it without asking the
 * remote system.
 *
 * Observed states count for OBSERVED_SECONDS, the transitional states set
 * by a power action ("starting", "stopping") for TRANSITION_SECONDS; older
 * values are shown as unknown.
 */
class PowerState
{
    public const ONLINE = 'online';
    public const OFFLINE = 'offline';
    public const STARTING = 'starting';
    public const STOPPING = 'stopping';

    public const TRANSITION_SECONDS = 120;
    public const OBSERVED_SECONDS = 900;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Maps the states of the provisioners and of Wings to the four panel states (null = unknown). */
    public static function normalize(mixed $remote): ?string
    {
        return match (is_string($remote) ? strtolower(trim($remote)) : '') {
            'running', 'online', 'started' => self::ONLINE,
            'stopped', 'offline', 'shutdown' => self::OFFLINE,
            'starting' => self::STARTING,
            'stopping' => self::STOPPING,
            default => null,
        };
    }

    /** The state a power action leads to while it runs (null = no power action). */
    public static function forAction(string $action): ?string
    {
        return match ($action) {
            'start', 'restart', 'reboot', 'reset' => self::STARTING,
            'stop', 'shutdown', 'kill' => self::STOPPING,
            default => null,
        };
    }

    /**
     * Records a state; unknown values are ignored. A storage error never
     * breaks the caller (the state is only a display hint).
     */
    public function record(int $serviceId, mixed $remoteState, string $source): void
    {
        $state = self::normalize($remoteState);
        if ($state === null) {
            return;
        }
        $this->store($serviceId, $state, $source);
    }

    public function recordAction(int $serviceId, string $action): void
    {
        $state = self::forAction($action);
        if ($state !== null) {
            $this->store($serviceId, $state, 'action');
        }
    }

    /** The state to show, or null when it is unknown or too old. */
    public static function effective(?string $state, ?string $checkedAt, DateTimeImmutable $now): ?string
    {
        if ($state === null || $checkedAt === null) {
            return null;
        }
        $checked = strtotime($checkedAt . ' UTC');
        if ($checked === false) {
            return null;
        }
        $age = $now->getTimestamp() - $checked;
        $limit = in_array($state, [self::STARTING, self::STOPPING], true) ? self::TRANSITION_SECONDS : self::OBSERVED_SECONDS;

        return $age <= $limit ? $state : null;
    }

    private function store(int $serviceId, string $state, string $source): void
    {
        try {
            $this->db->run(
                'INSERT INTO `nx_service_live_state` (`service_id`, `power_state`, `power_source`, `power_checked_at`) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `power_state` = VALUES(`power_state`), `power_source` = VALUES(`power_source`), `power_checked_at` = VALUES(`power_checked_at`)',
                [$serviceId, $state, mb_substr($source, 0, 20), $this->clock->nowString()],
            );
        } catch (Throwable $exception) {
            $this->logger->warning('Power state could not be stored', ['service' => $serviceId, 'message' => $exception->getMessage()]);
        }
    }
}
