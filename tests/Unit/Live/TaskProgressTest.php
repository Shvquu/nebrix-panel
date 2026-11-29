<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Live;

use Nebrix\Live\TaskProgress;
use PHPUnit\Framework\TestCase;

/**
 * The unified progress model: state, phase and percentage derived from the
 * stored service status, the Proxmox provisioning step, snapshot tasks,
 * package changes and tracked backups.
 */
final class TaskProgressTest extends TestCase
{
    /**
     * @param array<string, mixed> $row
     * @return array{kind: string, state: string, label: string, phase: string|null, percent: int|null}
     */
    private static function only(array $row): array
    {
        $tasks = TaskProgress::fromRow($row);
        self::assertCount(1, $tasks);

        return $tasks[0];
    }

    public function testSetupFollowsTheProvisioningSteps(): void
    {
        $queued = self::only(['category' => 'vps', 'status' => 'pending']);
        self::assertSame(['provision', 'queued', 'Your server is being set up', 'Waiting for the setup to start', 0], array_values($queued));

        $steps = [];
        foreach (['create', 'configure', 'start', 'done'] as $step) {
            $task = self::only(['category' => 'vps', 'status' => 'provisioning', 'step' => $step]);
            $steps[$step] = [$task['state'], $task['phase'], $task['percent']];
        }
        self::assertSame([
            'create' => ['running', 'Copying the template', 30],
            'configure' => ['running', 'Configuring the server', 60],
            'start' => ['finishing', 'Starting the server', 85],
            'done' => ['finishing', 'Finishing', 95],
        ], $steps);
        self::assertSame(40, self::only(['category' => 'lxc', 'status' => 'provisioning', 'step' => 'create'])['percent']);

        // Provisioners without steps: indeterminate.
        $game = self::only(['category' => 'minecraft', 'status' => 'provisioning']);
        self::assertSame(['provision', 'running', 'In progress', null], [$game['kind'], $game['state'], $game['phase'], $game['percent']]);
        self::assertSame('Your service is being set up', self::only(['category' => 'webhosting', 'status' => 'provisioning'])['label']);

        self::assertSame([], TaskProgress::fromRow(['category' => 'vps', 'status' => 'active', 'step' => 'done']));
        self::assertSame([], TaskProgress::fromRow(['category' => 'vps', 'status' => 'failed', 'step' => 'create']), 'Failed setups show the alert, not progress.');
    }

    public function testReinstallAndRestoreAreTellApart(): void
    {
        $reinstall = self::only(['category' => 'vps', 'status' => 'provisioning', 'step' => 'destroy', 'provisioned_at' => '2026-11-01 10:00:00']);
        self::assertSame(['reinstall', 'Your server is being reinstalled', 'Removing the old installation', 10], [$reinstall['kind'], $reinstall['label'], $reinstall['phase'], $reinstall['percent']]);

        $restore = self::only(['category' => 'lxc', 'status' => 'provisioning', 'step' => 'restore_reconcile', 'provisioned_at' => '2026-11-01 10:00:00']);
        self::assertSame(['restore', 'The backup is being restored', 'Applying the server configuration', 70], [$restore['kind'], $restore['label'], $restore['phase'], $restore['percent']]);
        self::assertSame('finishing', self::only(['category' => 'lxc', 'status' => 'provisioning', 'step' => 'restore_start'])['state']);
    }

    public function testSnapshotsPackageChangesAndTrackedTasks(): void
    {
        $base = ['category' => 'vps', 'status' => 'active'];
        self::assertSame(['snapshot_create', 'queued', 0], self::pick(self::only($base + ['snapshot_task' => 'create:queued:'])));
        self::assertSame(['snapshot_create', 'running', null], self::pick(self::only($base + ['snapshot_task' => 'create:running:'])));
        self::assertSame(['snapshot_rollback', 'running', 35], self::pick(self::only($base + ['snapshot_task' => 'rollback:running:rollback'])));
        self::assertSame(['snapshot_rollback', 'running', 60], self::pick(self::only($base + ['snapshot_task' => 'rollback:running:stop'])));
        self::assertSame(['snapshot_rollback', 'finishing', 90], self::pick(self::only($base + ['snapshot_task' => 'rollback:running:reconciled'])));
        self::assertSame([], TaskProgress::fromRow($base + ['snapshot_task' => 'unknown:running:']));

        self::assertSame(['package_change', 'waiting', null], self::pick(self::only($base + ['package_change' => 'pending_payment:upgrade'])));
        self::assertSame(['package_change', 'scheduled', null], self::pick(self::only($base + ['package_change' => 'scheduled:downgrade'])));
        self::assertSame(['package_change', 'running', 50], self::pick(self::only($base + ['package_change' => 'queued:upgrade'])));

        self::assertSame(['backup_create', 'running', null], self::pick(self::only($base + ['tracked_task' => 'backup_create'])));
        self::assertSame(['backup_restore', 'running', null], self::pick(self::only($base + ['tracked_task' => 'backup_restore'])));

        $several = TaskProgress::fromRow(['category' => 'vps', 'status' => 'provisioning', 'step' => 'configure', 'snapshot_task' => 'delete:queued:', 'package_change' => 'scheduled:downgrade']);
        self::assertSame(['provision', 'snapshot_delete', 'package_change'], array_column($several, 'kind'));
    }

    /**
     * @param array{kind: string, state: string, percent: int|null} $task
     * @return array{0: string, 1: string, 2: int|null}
     */
    private static function pick(array $task): array
    {
        return [$task['kind'], $task['state'], $task['percent']];
    }
}
