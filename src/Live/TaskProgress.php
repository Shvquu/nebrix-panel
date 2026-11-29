<?php

declare(strict_types=1);

namespace Nebrix\Live;

/**
 * Open tasks of a service, derived from what the panel already stores: the
 * service status (setup, reinstall, backup restore), open snapshot tasks
 * and open package changes. Labels are English source texts; the caller
 * translates them.
 */
final class TaskProgress
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const WAITING = 'waiting';
    public const SCHEDULED = 'scheduled';

    private const SERVER_CATEGORIES = ['vps', 'lxc', 'dedicated', 'minecraft'];

    /**
     * @param array<string, mixed> $row columns of LiveStatus::snapshot()
     * @return list<array{kind: string, state: string, label: string}>
     */
    public static function fromRow(array $row): array
    {
        $tasks = [];
        $server = in_array((string) ($row['category'] ?? ''), self::SERVER_CATEGORIES, true);
        $status = (string) ($row['status'] ?? '');

        if ($status === 'pending') {
            $tasks[] = ['kind' => 'provision', 'state' => self::QUEUED, 'label' => 'Waiting for the setup to start'];
        } elseif ($status === 'provisioning') {
            $kind = self::provisioningKind($row);
            $tasks[] = ['kind' => $kind, 'state' => self::RUNNING, 'label' => match ($kind) {
                'restore' => 'The backup is being restored',
                'reinstall' => $server ? 'Your server is being reinstalled' : 'Your service is being reinstalled',
                default => $server ? 'Your server is being set up' : 'Your service is being set up',
            }];
        }

        if (is_string($row['snapshot_task'] ?? null) && $row['snapshot_task'] !== '') {
            [$action, $state] = array_pad(explode(':', $row['snapshot_task'], 3), 3, '');
            if (in_array($action, ['create', 'rollback', 'delete'], true)) {
                $tasks[] = [
                    'kind' => 'snapshot_' . $action,
                    'state' => $state === 'running' ? self::RUNNING : self::QUEUED,
                    'label' => match ($action) {
                        'create' => 'A snapshot is being created',
                        'rollback' => 'The server is being reset to a snapshot',
                        default => 'A snapshot is being deleted',
                    },
                ];
            }
        }

        if (is_string($row['package_change'] ?? null) && $row['package_change'] !== '') {
            $state = explode(':', $row['package_change'], 2)[0];
            $tasks[] = match ($state) {
                'pending_payment' => ['kind' => 'package_change', 'state' => self::WAITING, 'label' => 'Package change: waiting for the payment'],
                'scheduled' => ['kind' => 'package_change', 'state' => self::SCHEDULED, 'label' => 'Package change scheduled for the end of the term'],
                default => ['kind' => 'package_change', 'state' => self::RUNNING, 'label' => 'The package is being changed'],
            };
        }

        return $tasks;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function provisioningKind(array $row): string
    {
        $step = (string) ($row['step'] ?? '');
        if (str_starts_with($step, 'restore')) {
            return 'restore';
        }

        return ($row['provisioned_at'] ?? null) !== null ? 'reinstall' : 'provision';
    }
}
