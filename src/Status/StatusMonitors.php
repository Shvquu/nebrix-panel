<?php

declare(strict_types=1);

namespace Nebrix\Status;

use Nebrix\Audit\AuditLogger;
use Nebrix\Authorization\Permission;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Shell\InAppNotifications;

/**
 * Automatic checks of the status page: TCP ports (e.g. a game server, SSH,
 * a web or mail server) that the scheduler connects to every 1–5 minutes.
 *
 * A monitor belongs to a component. It counts as down after the configured
 * number of failed checks in a row (so a single lost packet does not show an
 * outage); the component is then shown as "Partial outage" (some of its
 * monitors down) or "Major outage" (all down). Every check is counted per
 * day for the uptime bars of the public page. Staff with status.manage get
 * an in-app notification when a monitor goes down and when it is back.
 *
 * Host names and ports are internal: the public page and status.json only
 * show the component with its uptime.
 */
class StatusMonitors
{
    public const TYPES = ['tcp'];
    public const PENDING = 'pending';
    public const UP = 'up';
    public const DOWN = 'down';

    public const MAX_INTERVAL = 5;
    public const HISTORY_DAYS = 90;

    /** Host name (RFC 1123), IPv4 or IPv6 address. */
    public const HOST_PATTERN = '/^(?=.{1,253}$)((?!-)[A-Za-z0-9-]{1,63}(?<!-)\.)*(?!-)[A-Za-z0-9-]{1,63}(?<!-)\.?$|^[0-9A-Fa-f:.]{2,45}$/';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly TcpProbe $probe,
        private readonly ?InAppNotifications $notifications = null,
    ) {
    }

    public static function validHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return preg_match(self::HOST_PATTERN, $host) === 1 && !str_contains($host, ':');
    }

    /**
     * All monitors with the name of their component (admin list).
     *
     * @return list<array<string, mixed>>
     */
    public function all(?int $componentId = null): array
    {
        return $this->db->fetchAll(
            'SELECT m.*, c.`name` AS component_name FROM `nx_status_monitors` m JOIN `nx_status_components` c ON c.`id` = m.`component_id`'
            . ($componentId !== null ? ' WHERE m.`component_id` = ' . $componentId : '') . ' ORDER BY c.`sort_order`, c.`name`, m.`name`',
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_status_monitors` WHERE `id` = ?', [$id]);
    }

    /**
     * @param array{component_id: int, name: string, host: string, port: int, interval_minutes: int, timeout_seconds: int, failure_threshold: int, is_enabled: bool} $data
     */
    public function save(?int $id, array $data, int $actorId, ?string $ip): int
    {
        $now = $this->clock->nowString();
        $row = [
            'component_id' => $data['component_id'],
            'name' => mb_substr($data['name'], 0, 100),
            'type' => 'tcp',
            'host' => strtolower(trim($data['host'], " \t[]")),
            'port' => max(1, min(65535, $data['port'])),
            'interval_minutes' => max(1, min(self::MAX_INTERVAL, $data['interval_minutes'])),
            'timeout_seconds' => max(1, min(30, $data['timeout_seconds'])),
            'failure_threshold' => max(1, min(10, $data['failure_threshold'])),
            'is_enabled' => $data['is_enabled'] ? 1 : 0,
            'updated_at' => $now,
        ];
        if ($id === null) {
            $id = $this->db->insert('nx_status_monitors', $row + ['state' => self::PENDING, 'created_at' => $now]);
        } else {
            $old = $this->find($id);
            // A new target starts over: the old result says nothing about it.
            if ($old !== null && ((string) $old['host'] !== $row['host'] || (int) $old['port'] !== $row['port'] || !$data['is_enabled'])) {
                $row += ['state' => self::PENDING, 'consecutive_failures' => 0, 'last_checked_at' => null, 'last_latency_ms' => null, 'last_error' => null];
            }
            $this->db->update('nx_status_monitors', $row, ['id' => $id]);
        }
        $this->audit->log($actorId, 'status.monitor_saved', 'status_monitor', $id, ['host' => $row['host'], 'port' => $row['port']], $ip);

        return $id;
    }

    public function delete(int $id, int $actorId, ?string $ip): void
    {
        $this->db->transaction(function () use ($id): void {
            $this->db->run('DELETE FROM `nx_status_monitor_days` WHERE `monitor_id` = ?', [$id]);
            $this->db->run('DELETE FROM `nx_status_monitors` WHERE `id` = ?', [$id]);
        });
        $this->audit->log($actorId, 'status.monitor_deleted', 'status_monitor', $id, [], $ip);
    }

    /** Removes the monitors of a deleted component (StatusService::deleteComponent). */
    public function deleteForComponent(int $componentId): void
    {
        $this->db->run('DELETE d FROM `nx_status_monitor_days` d JOIN `nx_status_monitors` m ON m.`id` = d.`monitor_id` WHERE m.`component_id` = ?', [$componentId]);
        $this->db->run('DELETE FROM `nx_status_monitors` WHERE `component_id` = ?', [$componentId]);
    }

    /**
     * Scheduler (every minute): checks every enabled monitor whose interval
     * has passed, all at the same time.
     *
     * @return array{checked: int, up: int, down: int, changed: int}
     */
    public function runDue(): array
    {
        // 20 seconds of slack: a run that starts a little early must not skip a whole interval.
        $now = $this->clock->now();
        $due = [];
        foreach ($this->db->fetchAll('SELECT * FROM `nx_status_monitors` WHERE `is_enabled` = 1 ORDER BY `id`') as $monitor) {
            $last = $monitor['last_checked_at'] !== null ? new \DateTimeImmutable((string) $monitor['last_checked_at']) : null;
            if ($last === null || $now->getTimestamp() - $last->getTimestamp() >= (int) $monitor['interval_minutes'] * 60 - 20) {
                $due[(int) $monitor['id']] = $monitor;
            }
        }

        return $this->check($due);
    }

    /**
     * Checks one monitor right away (button in the administration).
     *
     * @return array{up: bool, latency_ms: int|null, error: string|null}
     */
    public function checkNow(int $id): array
    {
        $monitor = $this->find($id) ?? throw new \RuntimeException('Not found.');
        $results = $this->probe->probe([$id => ['host' => (string) $monitor['host'], 'port' => (int) $monitor['port'], 'timeout' => (int) $monitor['timeout_seconds']]]);
        $this->record($monitor, $results[$id]);

        return $results[$id];
    }

    /**
     * @param array<int, array<string, mixed>> $monitors by ID
     * @return array{checked: int, up: int, down: int, changed: int}
     */
    private function check(array $monitors): array
    {
        $summary = ['checked' => 0, 'up' => 0, 'down' => 0, 'changed' => 0];
        if ($monitors === []) {
            return $summary;
        }
        $targets = [];
        foreach ($monitors as $id => $monitor) {
            $targets[$id] = ['host' => (string) $monitor['host'], 'port' => (int) $monitor['port'], 'timeout' => (int) $monitor['timeout_seconds']];
        }
        foreach ($this->probe->probe($targets) as $id => $result) {
            $summary['checked']++;
            $summary[$result['up'] ? 'up' : 'down']++;
            if ($this->record($monitors[$id], $result)) {
                $summary['changed']++;
            }
        }

        return $summary;
    }

    /**
     * Stores a result; returns true when the monitor went down or came back.
     *
     * @param array<string, mixed> $monitor
     * @param array{up: bool, latency_ms: int|null, error: string|null} $result
     */
    private function record(array $monitor, array $result): bool
    {
        $now = $this->clock->nowString();
        $old = (string) $monitor['state'];
        $failures = $result['up'] ? 0 : (int) $monitor['consecutive_failures'] + 1;
        $state = match (true) {
            $result['up'] => self::UP,
            $failures >= max(1, (int) $monitor['failure_threshold']) => self::DOWN,
            default => $old,
        };
        $changed = $state !== $old;
        $this->db->update('nx_status_monitors', [
            'state' => $state,
            'consecutive_failures' => min(65535, $failures),
            'last_checked_at' => $now,
            'last_latency_ms' => $result['latency_ms'],
            'last_error' => $result['up'] ? null : mb_substr((string) $result['error'], 0, 255),
            'state_changed_at' => $changed ? $now : $monitor['state_changed_at'],
        ], ['id' => (int) $monitor['id']]);
        $this->db->run(
            'INSERT INTO `nx_status_monitor_days` (`monitor_id`, `day`, `checks`, `up_checks`, `latency_ms_sum`) VALUES (?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE `checks` = `checks` + 1, `up_checks` = `up_checks` + VALUES(`up_checks`), `latency_ms_sum` = `latency_ms_sum` + VALUES(`latency_ms_sum`)',
            [(int) $monitor['id'], substr($now, 0, 10), $result['up'] ? 1 : 0, $result['up'] ? (int) $result['latency_ms'] : 0],
        );
        // The first result of a new monitor is no change worth a notification.
        if ($changed && ($state === self::DOWN || $old === self::DOWN)) {
            $this->notifyStaff($monitor, $state, $now);
        }

        return $changed && $old !== self::PENDING;
    }

    /** @param array<string, mixed> $monitor */
    private function notifyStaff(array $monitor, string $state, string $now): void
    {
        if ($this->notifications === null) {
            return;
        }
        $staff = array_map('intval', array_column($this->db->fetchAll(
            "SELECT u.`id` FROM `nx_users` u JOIN `nx_roles` r ON r.`id` = u.`role_id`
              WHERE u.`status` = 'active' AND r.`is_staff` = 1
                AND (r.`slug` = 'super_admin' OR EXISTS (SELECT 1 FROM `nx_role_permissions` p WHERE p.`role_id` = r.`id` AND p.`permission` = ?))
              ORDER BY u.`id` LIMIT 500",
            [Permission::STATUS_MANAGE],
        ), 'id'));
        $type = $state === self::DOWN ? 'staff_monitor_down' : 'staff_monitor_up';
        foreach ($staff as $userId) {
            $this->notifications->notify($userId, $type, ['name' => (string) $monitor['name']], '/admin/status', 'monitor:' . $monitor['id'] . ':' . $state . ':' . $now, InAppNotifications::STAFF);
        }
    }

    /**
     * Uptime of the components with monitors over the last days (all their
     * monitors together, by UTC day), oldest day first.
     *
     * @param list<int> $componentIds
     * @return array<int, array{percent: float|null, days: list<array{day: string, checks: int, percent: float|null, level: string}>}>
     */
    public function uptime(array $componentIds, int $days = self::HISTORY_DAYS): array
    {
        $componentIds = array_values(array_unique(array_filter($componentIds, static fn (int $id): bool => $id > 0)));
        if ($componentIds === []) {
            return [];
        }
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $from = $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $rows = $this->db->fetchAll(
            'SELECT m.`component_id`, d.`day`, SUM(d.`checks`) AS checks, SUM(d.`up_checks`) AS up_checks
               FROM `nx_status_monitor_days` d JOIN `nx_status_monitors` m ON m.`id` = d.`monitor_id`
              WHERE m.`component_id` IN (' . implode(',', $componentIds) . ') AND d.`day` >= ?
              GROUP BY m.`component_id`, d.`day`',
            [$from],
        );
        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(int) $row['component_id']][substr((string) $row['day'], 0, 10)] = [(int) $row['checks'], (int) $row['up_checks']];
        }
        $result = [];
        foreach ($componentIds as $componentId) {
            if (!isset($byDay[$componentId])) {
                continue;
            }
            $list = [];
            $checks = 0;
            $up = 0;
            for ($i = $days - 1; $i >= 0; $i--) {
                $day = $today->modify('-' . $i . ' days')->format('Y-m-d');
                [$dayChecks, $dayUp] = $byDay[$componentId][$day] ?? [0, 0];
                $checks += $dayChecks;
                $up += $dayUp;
                $percent = $dayChecks > 0 ? round($dayUp / $dayChecks * 100, 2) : null;
                $list[] = ['day' => $day, 'checks' => $dayChecks, 'percent' => $percent, 'level' => self::level($percent)];
            }
            $result[$componentId] = ['percent' => $checks > 0 ? round($up / $checks * 100, 2) : null, 'days' => $list];
        }

        return $result;
    }

    /** Colour of a day bar: none (no data), up, minor (≥ 99 %), partial (≥ 95 %), major. */
    public static function level(?float $percent): string
    {
        return match (true) {
            $percent === null => 'none',
            $percent >= 99.95 => 'up',
            $percent >= 99.0 => 'minor',
            $percent >= 95.0 => 'partial',
            default => 'major',
        };
    }

    /** Scheduler (daily): removes day counts older than the history. */
    public function purgeHistory(): int
    {
        $before = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('-' . self::HISTORY_DAYS . ' days')->format('Y-m-d');

        return $this->db->run('DELETE FROM `nx_status_monitor_days` WHERE `day` < ?', [$before])->rowCount();
    }
}
