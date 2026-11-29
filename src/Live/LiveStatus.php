<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Account\TeamService;
use Nebrix\Auth\User;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\View\Translator;

/**
 * Live state of services for the status stream and the polling fallback:
 * status, the last known power state and open tasks – read from the
 * database with one query per call, never from the remote systems.
 */
class LiveStatus
{
    /** At most this many services per stream (larger accounts see the first ones live). */
    public const MAX_SERVICES = 500;

    public function __construct(
        private readonly Connection $db,
        private readonly TeamService $team,
        private readonly Translator $translator,
        private readonly Clock $clock,
    ) {
    }

    /** Own services plus those shared with the user with "services.view". */
    public function scopeFor(User $user): LiveScope
    {
        $shared = [];
        foreach ($this->team->memberships($user->id) as $membership) {
            if (in_array('services.view', $membership['permission_list'], true)) {
                $shared[(int) $membership['owner_id']] = ['all' => (int) $membership['all_services'] === 1, 'ids' => $membership['service_list']];
            }
        }

        return LiveScope::forUser($user->id, $shared);
    }

    /**
     * States of all services in the scope (one query). With a stream slot
     * the result also tells whether the stream still owns it.
     *
     * @param array{user: int, tab: string, token: string}|null $slot
     * @return array{slot_owned: bool, services: array<int, array<string, mixed>>}
     */
    public function snapshot(LiveScope $scope, ?array $slot = null): array
    {
        $params = [$slot['user'] ?? 0, $slot['tab'] ?? ''];
        if ($scope->serviceId !== null) {
            $condition = 's.`id` = ?';
            $params[] = $scope->serviceId;
        } elseif ($scope->ownerIds !== []) {
            $condition = 's.`user_id` IN (' . implode(', ', array_fill(0, count($scope->ownerIds), '?')) . ") AND s.`status` <> 'cancelled'";
            array_push($params, ...$scope->ownerIds);
        } else {
            $condition = '1 = 0';
        }

        // The derived one-row table keeps the slot check in the same query even without services.
        $rows = $this->db->fetchAll(
            "SELECT slot.`token` AS slot_token, s.`id`, s.`user_id`, s.`category`, s.`status`, s.`provisioned_at`,
                    JSON_UNQUOTE(JSON_EXTRACT(s.`remote`, '$.step')) AS step,
                    ls.`power_state`, ls.`power_checked_at`,
                    (SELECT CONCAT(t.`action`, ':', t.`status`, ':', COALESCE(t.`phase`, '')) FROM `nx_server_snapshot_tasks` t
                      WHERE t.`service_id` = s.`id` AND t.`status` IN ('queued', 'running') ORDER BY t.`id` DESC LIMIT 1) AS snapshot_task,
                    (SELECT CONCAT(c.`status`, ':', c.`direction`) FROM `nx_service_changes` c
                      WHERE c.`service_id` = s.`id` AND c.`status` IN ('pending_payment', 'scheduled', 'queued') ORDER BY c.`id` DESC LIMIT 1) AS package_change,
                    (SELECT k.`kind` FROM `nx_service_tasks` k
                      WHERE k.`service_id` = s.`id` AND k.`status` = 'running' ORDER BY k.`id` DESC LIMIT 1) AS tracked_task
             FROM (SELECT (SELECT `token` FROM `nx_live_streams` WHERE `user_id` = ? AND `tab` = ?) AS token) slot
             LEFT JOIN `nx_services` s ON " . $condition . '
             LEFT JOIN `nx_service_live_state` ls ON ls.`service_id` = s.`id`
             ORDER BY s.`id` LIMIT ' . self::MAX_SERVICES,
            $params,
        );

        $services = [];
        $slotToken = null;
        foreach ($rows as $row) {
            $slotToken = $row['slot_token'] ?? null;
            if ($row['id'] === null || !$scope->covers((int) $row['id'], (int) $row['user_id'])) {
                continue;
            }
            $services[(int) $row['id']] = $this->payload($row);
        }

        return [
            'slot_owned' => $slot === null || (is_string($slotToken) && hash_equals($slotToken, $slot['token'])),
            'services' => $services,
        ];
    }

    /**
     * Live state of one service (initial page render).
     *
     * @return array<string, mixed>|null
     */
    public function forService(int $serviceId): ?array
    {
        return $this->snapshot(LiveScope::forService($serviceId))['services'][$serviceId] ?? null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function payload(array $row): array
    {
        $status = (string) $row['status'];
        $power = $status === 'active'
            ? PowerState::effective(isset($row['power_state']) ? (string) $row['power_state'] : null, isset($row['power_checked_at']) ? (string) $row['power_checked_at'] : null, $this->clock->now())
            : null;
        $tasks = [];
        foreach (TaskProgress::fromRow($row) as $task) {
            $tasks[] = [
                'label' => $this->translator->translate($task['label']),
                'phase' => $task['phase'] !== null ? $this->translator->translate($task['phase']) : null,
            ] + $task;
        }

        return [
            'id' => (int) $row['id'],
            'status' => $status,
            'status_label' => $this->translator->translate($status),
            'status_class' => self::statusClass($status),
            'power' => $power,
            'power_label' => $power !== null ? $this->translator->translate(self::powerLabel($power)) : null,
            'tasks' => $tasks,
        ];
    }

    public static function powerLabel(string $power): string
    {
        return match ($power) {
            PowerState::ONLINE => 'Online',
            PowerState::OFFLINE => 'Offline',
            PowerState::STARTING => 'Starting …',
            default => 'Stopping …',
        };
    }

    /** Same badge classes as the status_class Twig filter for service states. */
    public static function statusClass(string $status): string
    {
        return match ($status) {
            'active' => 'badge-success',
            'pending', 'provisioning' => 'badge-warning',
            'suspended', 'failed', 'cancelled', 'terminated' => 'badge-danger',
            default => 'badge-neutral',
        };
    }
}
