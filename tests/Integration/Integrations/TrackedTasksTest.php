<?php

declare(strict_types=1);

namespace Nebrix\Tests\Integration\Integrations;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Nebrix\Live\LiveStatus;
use Nebrix\Live\TrackedTasks;
use Nebrix\Provisioning\ServiceActionRunner;
use Nebrix\Scheduler\Scheduler;
use Nebrix\Service\ServiceRepository;

/**
 * Backups and restores started from the panel are followed by the
 * scheduler (Pterodactyl and Proxmox fakes) and shown as task progress.
 */
final class TrackedTasksTest extends IntegrationTestCase
{
    /** @var list<array<string, mixed>> */
    private array $backups = [];

    private ?string $serverStatus = null;

    /** @var array<string, array{status: string, exitstatus?: string}> */
    private array $tasks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:00'));
    }

    private function pterodactyl(): int
    {
        $integrationId = $this->createIntegration('pterodactyl', ['base_url' => 'https://203.0.113.20', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $base = '/api/client/servers/1a7ce997';
        $list = fn (): Response => new Response(200, [], json_encode(['object' => 'list', 'data' => array_map(static fn (array $b): array => ['object' => 'backup', 'attributes' => $b], $this->backups)], JSON_THROW_ON_ERROR));
        $this->http
            ->on('GET', $base . '/backups', $list)
            ->on('POST', $base . '/backups', function (): Response {
                $this->backups[] = ['uuid' => sprintf('%08d-259b-452e-8b4e-cecc464142ca', count($this->backups) + 1), 'name' => 'Backup', 'bytes' => 0, 'created_at' => '2026-11-30T12:00:00+00:00', 'completed_at' => null, 'is_successful' => false, 'is_locked' => false];

                return new Response(200, [], json_encode(['object' => 'backup', 'attributes' => end($this->backups)], JSON_THROW_ON_ERROR));
            })
            ->on('POST', $base . '/backups/(?<uuid>[a-f0-9-]{36})/restore', function (): Response {
                $this->serverStatus = 'restoring_backup';

                return new Response(204);
            })
            ->on('GET', $base, fn (): Response => new Response(200, [], json_encode(['object' => 'server', 'attributes' => ['identifier' => '1a7ce997', 'status' => $this->serverStatus, 'is_installing' => false]], JSON_THROW_ON_ERROR)));

        return $integrationId;
    }

    public function testPterodactylBackupAndRestoreAreFollowedUntilTheyFinish(): void
    {
        $service = $this->createService($this->createUser(), 'minecraft', $this->pterodactyl(), ['memory_mb' => 1024, 'disk_mb' => 1024, 'backups' => 3]);
        $this->app->container()->get(ServiceRepository::class)->mergeRemote($service->id, ['server_id' => 900, 'identifier' => '1a7ce997']);
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $service->id]);
        $runner = $this->app->container()->get(ServiceActionRunner::class);
        $tracked = $this->app->container()->get(TrackedTasks::class);
        $live = $this->app->container()->get(LiveStatus::class);

        $runner->run($this->reload($service->id), 'backup_create', [], null, null);
        self::assertSame('running', $this->db->fetchValue('SELECT status FROM nx_service_tasks WHERE service_id = ? AND kind = ?', [$service->id, 'backup_create']));
        $tasks = $live->forService($service->id)['tasks'] ?? [];
        self::assertSame(['backup_create'], array_column($tasks, 'kind'));
        self::assertNull($tasks[0]['percent'], 'Indeterminate progress.');

        self::assertSame(0, $tracked->poll(), 'Still running.');
        self::assertNotNull($this->db->fetchValue('SELECT checked_at FROM nx_service_tasks WHERE service_id = ?', [$service->id]));

        $this->backups[0]['completed_at'] = '2026-11-30T12:03:00+00:00';
        $this->backups[0]['is_successful'] = true;
        self::assertSame(1, $tracked->poll());
        self::assertSame('done', $this->db->fetchValue('SELECT status FROM nx_service_tasks WHERE service_id = ?', [$service->id]));
        self::assertSame([], $live->forService($service->id)['tasks'] ?? null);

        // Restore: running while Pterodactyl reports "restoring_backup".
        $runner->run($this->reload($service->id), 'backup_restore', ['backup' => $this->backups[0]['uuid']], null, null);
        self::assertSame(['backup_restore'], array_column($live->forService($service->id)['tasks'] ?? [], 'kind'));
        self::assertSame(0, $tracked->poll());
        // A status that says nothing about the restore (e.g. suspended in the panel): keep waiting.
        $this->serverStatus = 'suspended';
        self::assertSame(0, $tracked->poll());
        $this->serverStatus = null;
        // Through the scheduler task.
        $results = $this->app->container()->get(Scheduler::class)->run(true);
        self::assertSame('1 tracked task(s) finished', $results['live.tasks'] ?? null);
        self::assertSame('done', $this->db->fetchValue("SELECT status FROM nx_service_tasks WHERE service_id = ? AND kind = 'backup_restore'", [$service->id]));

        // Other actions are not tracked.
        self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_service_tasks WHERE service_id = ?', [$service->id]));
    }

    public function testProxmoxBackupFollowsTheVzdumpTaskAndOldTasksExpire(): void
    {
        $integrationId = $this->createIntegration('proxmox', ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => 'secret']);
        $this->http->on('GET', '/api2/json/nodes/pve1/tasks/(?<upid>[^/]+)/status', fn ($request, array $m): Response => new Response(200, [], json_encode(['data' => $this->tasks[rawurldecode($m['upid'])] ?? ['status' => 'running']], JSON_THROW_ON_ERROR)));
        $service = $this->createService($this->createUser(), 'lxc', $integrationId, []);
        $upid = 'UPID:pve1:0000ABCD:00000001:6745A1B0:vzdump:20101:nebrix@pve!panel:';
        $this->app->container()->get(ServiceRepository::class)->mergeRemote($service->id, ['node' => 'pve1', 'vmid' => 20101, 'backup_upid' => $upid]);
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $service->id]);
        $tracked = $this->app->container()->get(TrackedTasks::class);

        $tracked->start($this->reload($service->id), 'backup_create', null);
        $tracked->start($this->reload($service->id), 'backup_restore', null);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_service_tasks WHERE service_id = ?', [$service->id]), 'Proxmox restores run through the provisioning queue (not tracked here).');

        $this->tasks[$upid] = ['status' => 'running'];
        self::assertSame(0, $tracked->poll());
        $this->tasks[$upid] = ['status' => 'stopped', 'exitstatus' => 'ERROR: no space left'];
        self::assertSame(1, $tracked->poll());
        self::assertSame('failed', $this->db->fetchValue('SELECT status FROM nx_service_tasks WHERE service_id = ?', [$service->id]));

        // A task that never ends is given up after six hours; a remote error keeps it running.
        $tracked->start($this->reload($service->id), 'backup_create', null);
        $this->tasks[$upid] = ['status' => 'running'];
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 18:30:00'));
        self::assertSame(1, $tracked->poll());
        self::assertSame('expired', $this->db->fetchValue('SELECT status FROM nx_service_tasks WHERE service_id = ? ORDER BY id DESC LIMIT 1', [$service->id]));

        $tracked->start($this->reload($service->id), 'backup_create', null);
        $this->http->on('GET', '/api2/json/nodes/pve1/tasks/(?<upid>[^/]+)/status', [], 500);
        self::assertSame(0, $tracked->poll());
        self::assertSame('running', $this->db->fetchValue('SELECT status FROM nx_service_tasks WHERE service_id = ? ORDER BY id DESC LIMIT 1', [$service->id]));
    }
}
