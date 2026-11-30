<?php

declare(strict_types=1);

namespace Nebrix\Live;

/**
 * Unified progress of the open tasks of a service, derived from what the
 * panel already stores – never from the remote systems:
 *
 * - setup, reinstall and backup restore: the service status and, for
 *   Proxmox, the step of the provisioning state machine (remote.step:
 *   destroy → create → configure → start, restore → restore_reconcile →
 *   restore_start),
 * - snapshot tasks (nx_server_snapshot_tasks: queued/running and the
 *   rollback phase),
 * - package changes (nx_service_changes),
 * - backups and Pterodactyl restores followed by the scheduler
 *   (nx_service_tasks).
 *
 * Every task has a state (queued → running → finishing, or waiting /
 * scheduled for package changes), a percentage where the phase is known
 * (null = indeterminate) and a phase text. Texts are English source
 * strings; the caller translates them.
 */
final class TaskProgress
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const FINISHING = 'finishing';
    public const WAITING = 'waiting';
    public const SCHEDULED = 'scheduled';

    private const SERVER_CATEGORIES = ['vps', 'lxc', 'dedicated', 'minecraft'];

    /** Proxmox provisioning steps: [phase, percent]. "create" depends on the guest type. */
    private const STEPS = [
        'destroy' => ['Removing the old installation', 10],
        'configure' => ['Configuring the server', 60],
        'start' => ['Starting the server', 85],
        'done' => ['Finishing', 95],
        'restore' => ['Restoring the backup', 35],
        'restore_reconcile' => ['Applying the server configuration', 70],
        'restore_start' => ['Starting the server', 85],
    ];

    /**
     * @param array<string, mixed> $row columns of LiveStatus::snapshot()
     * @return list<array{kind: string, state: string, label: string, phase: string|null, percent: int|null}>
     */
    public static function fromRow(array $row): array
    {
        $tasks = [];
        $server = in_array((string) ($row['category'] ?? ''), self::SERVER_CATEGORIES, true);
        $status = (string) ($row['status'] ?? '');

        if ($status === 'pending' || $status === 'provisioning') {
            $kind = self::provisioningKind($row);
            $label = match ($kind) {
                'restore' => 'The backup is being restored',
                'reinstall' => $server ? 'Your server is being reinstalled' : 'Your service is being reinstalled',
                default => $server ? 'Your server is being set up' : 'Your service is being set up',
            };
            if ($status === 'pending') {
                $tasks[] = self::task($kind, self::QUEUED, $label, 'Waiting for the setup to start', 0);
            } else {
                [$phase, $percent] = self::step($row);
                $tasks[] = self::task($kind, $percent !== null && $percent >= 85 ? self::FINISHING : self::RUNNING, $label, $phase, $percent);
            }
        }

        if (is_string($row['snapshot_task'] ?? null) && $row['snapshot_task'] !== '') {
            [$action, $state, $phase] = array_pad(explode(':', $row['snapshot_task'], 3), 3, '');
            if (in_array($action, ['create', 'rollback', 'delete'], true)) {
                $label = match ($action) {
                    'create' => 'A snapshot is being created',
                    'rollback' => 'The server is being reset to a snapshot',
                    default => 'A snapshot is being deleted',
                };
                if ($state !== 'running') {
                    $tasks[] = self::task('snapshot_' . $action, self::QUEUED, $label, 'Queued', 0);
                } elseif ($action === 'rollback') {
                    $tasks[] = match ($phase) {
                        'stop' => self::task('snapshot_rollback', self::RUNNING, $label, 'Stopping the server', 60),
                        'reconciled' => self::task('snapshot_rollback', self::FINISHING, $label, 'Starting the server', 90),
                        default => self::task('snapshot_rollback', self::RUNNING, $label, 'Resetting the server', 35),
                    };
                } else {
                    $tasks[] = self::task('snapshot_' . $action, self::RUNNING, $label, 'In progress', null);
                }
            }
        }

        if (is_string($row['package_change'] ?? null) && $row['package_change'] !== '') {
            $tasks[] = match (explode(':', $row['package_change'], 2)[0]) {
                'pending_payment' => self::task('package_change', self::WAITING, 'Package change: waiting for the payment', null, null),
                'scheduled' => self::task('package_change', self::SCHEDULED, 'Package change scheduled for the end of the term', null, null),
                default => self::task('package_change', self::RUNNING, 'The package is being changed', 'Applying the new resources', 50),
            };
        }

        if (is_string($row['tracked_task'] ?? null) && $row['tracked_task'] !== '' && $status === 'active') {
            $tasks[] = match ($row['tracked_task']) {
                'backup_restore' => self::task('backup_restore', self::RUNNING, 'The backup is being restored', 'In progress', null),
                'software_change' => self::task('software_change', self::RUNNING, 'The server software is being changed', 'The server is being reinstalled', null),
                default => self::task('backup_create', self::RUNNING, 'A backup is being created', 'In progress', null),
            };
        }

        return $tasks;
    }

    /**
     * @return array{kind: string, state: string, label: string, phase: string|null, percent: int|null}
     */
    private static function task(string $kind, string $state, string $label, ?string $phase, ?int $percent): array
    {
        return ['kind' => $kind, 'state' => $state, 'label' => $label, 'phase' => $phase, 'percent' => $percent];
    }

    /**
     * Phase and percentage of a running setup: known for the Proxmox state
     * machine, indeterminate for the other provisioners.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: int|null}
     */
    private static function step(array $row): array
    {
        $step = (string) ($row['step'] ?? '');
        if ($step === 'create') {
            return (string) ($row['category'] ?? '') === 'lxc' ? ['Creating the container', 40] : ['Copying the template', 30];
        }

        return self::STEPS[$step] ?? ['In progress', null];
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
