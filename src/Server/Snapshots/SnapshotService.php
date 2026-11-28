<?php

declare(strict_types=1);

namespace Nebrix\Server\Snapshots;

use Nebrix\Audit\AuditLogger;
use Nebrix\Cache\SecureCache;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\Proxmox\ProxmoxClient;
use Nebrix\Provisioning\ProvisionerRegistry;
use Nebrix\Provisioning\ProxmoxProvisioner;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Queue\JobQueue;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Psr\Log\LoggerInterface;

/**
 * Snapshots of Proxmox servers (create, roll back, delete).
 *
 * Requests are recorded in nx_server_snapshot_tasks and executed by the
 * queue worker (job "service.snapshot"); the customer sees each task's state.
 * The number of snapshots is limited per product ("max_snapshots"); only one
 * task runs per server at a time, and none while the server is reinstalled
 * or restored (status provisioning) or a backup runs. Every remote call
 * checks the guest's ownership marker first.
 *
 * Rollbacks: a snapshot contains the guest configuration of its time, which
 * Proxmox restores (CPU, memory, interfaces with addresses and rate limits).
 * The rollback therefore never starts the guest itself; afterwards the
 * configuration is reconciled with the panel (current package, addresses
 * assigned to the service – ProxmoxProvisioner::reconcileGuest) and only
 * then the guest is started again if it was running before. If the
 * reconciliation fails, the guest stays stopped and the task is flagged for
 * the staff ("needs_review"); the server cannot be started until staff have
 * checked it. Snapshots taken before a package change or the removal of an
 * additional address cannot be restored at all (SnapshotLocks).
 */
class SnapshotService
{
    public const JOB_TYPE = 'service.snapshot';

    public const ACTIONS = ['create', 'rollback', 'delete'];

    public const NOT_RESTORABLE = 'This snapshot was taken before the package or the IP addresses of the server were changed and can no longer be restored. Create a new snapshot instead.';

    private const CACHE_SECONDS = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly JobQueue $jobs,
        private readonly AuditLogger $audit,
        private readonly ServiceRepository $services,
        private readonly ProvisionerRegistry $provisioners,
        private readonly SecureCache $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Snapshot limit of the service (service configuration, else the product's current one). */
    public function maxSnapshots(Service $service): int
    {
        $max = $service->config('max_snapshots');
        if ($max === null && $service->productId !== null) {
            $config = json_decode((string) $this->db->fetchValue('SELECT `provisioning_config` FROM `nx_products` WHERE `id` = ?', [$service->productId]), true);
            $max = is_array($config) ? ($config['max_snapshots'] ?? 0) : 0;
        }

        return max(0, min(50, (int) $max));
    }

    /** Whether the feature is offered for the service (no remote call). */
    public function available(Service $service): bool
    {
        return in_array($service->category, [ProductCategory::VPS, ProductCategory::LXC], true)
            && $this->provisioners->supportsService($service)
            && isset($service->remote['node'], $service->remote['vmid'])
            && in_array($service->status, [Service::STATUS_ACTIVE, Service::STATUS_PROVISIONING], true)
            && $this->maxSnapshots($service) > 0;
    }

    /**
     * Snapshots of the guest (newest first), read live.
     *
     * @return list<array{name: string, description: string, snaptime: int, parent: string|null, restorable: bool}>
     *
     * @throws IntegrationException
     */
    public function snapshots(Service $service): array
    {
        [$client, $node, $vmid, $type] = $this->guest($service);
        $snapshots = $client->snapshots($node, $type, $vmid);
        usort($snapshots, static fn (array $a, array $b): int => $b['snaptime'] <=> $a['snaptime']);

        return $this->withRestorable($service, $snapshots);
    }

    /**
     * Snapshots for the customer page: cached briefly (the cache is dropped
     * when a task is requested or finished). Requests always check live.
     *
     * @return list<array{name: string, description: string, snaptime: int, parent: string|null, restorable: bool}>
     *
     * @throws IntegrationException
     */
    public function cachedSnapshots(Service $service): array
    {
        $cached = $this->cache->get($this->cacheKey($service->id));
        $list = $cached !== null ? json_decode($cached, true) : null;
        if (is_array($list)) {
            $snapshots = [];
            foreach ($list as $entry) {
                if (is_array($entry) && is_string($entry['name'] ?? null)) {
                    $snapshots[] = ['name' => $entry['name'], 'description' => (string) ($entry['description'] ?? ''), 'snaptime' => (int) ($entry['snaptime'] ?? 0), 'parent' => is_string($entry['parent'] ?? null) ? $entry['parent'] : null];
                }
            }

            return $this->withRestorable($service, $snapshots);
        }
        $snapshots = $this->snapshots($service);
        $this->cache->put($this->cacheKey($service->id), json_encode(array_map(static fn (array $s): array => array_diff_key($s, ['restorable' => true]), $snapshots), JSON_THROW_ON_ERROR), self::CACHE_SECONDS);

        return $snapshots;
    }

    /**
     * @return list<array<string, mixed>> the latest tasks of the service
     */
    public function tasks(int $serviceId, int $limit = 10): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_server_snapshot_tasks` WHERE `service_id` = ? ORDER BY `id` DESC LIMIT ' . max(1, min(50, $limit)), [$serviceId]);
    }

    /**
     * Rollbacks whose configuration could not be reconciled (the server stays
     * stopped until staff have checked it).
     *
     * @return list<array<string, mixed>>
     */
    public function reviewTasks(int $serviceId): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_server_snapshot_tasks` WHERE `service_id` = ? AND `needs_review` = 1 ORDER BY `id`', [$serviceId]);
    }

    /**
     * Why no snapshot task can be started right now (null = it can).
     *
     * @throws IntegrationException
     */
    public function blocker(Service $service): ?string
    {
        if (!$service->isActive()) {
            return 'Snapshots are not available while the server is being set up, reinstalled or restored.';
        }
        if ($this->openTask($service->id) !== null) {
            return 'A snapshot task is still running. Please wait until it is finished.';
        }
        if ($this->reviewTasks($service->id) !== []) {
            return 'The server is being checked by our support team after a snapshot rollback. It stays stopped until the check is finished.';
        }
        if ($this->backupRunning($service)) {
            return 'A backup of the server is running. Please wait until it is finished.';
        }

        return null;
    }

    /**
     * Records a snapshot request and queues it.
     *
     * @throws ServiceStateException with a user-facing message
     * @throws IntegrationException
     */
    public function request(Service $service, string $action, string $name, ?string $description, ?int $actorId, ?string $ip): int
    {
        if (!in_array($action, self::ACTIONS, true) || !$this->available($service)) {
            throw new ServiceStateException('Snapshots are not available for this server.');
        }
        if (!ProxmoxClient::isSnapshotName($name)) {
            throw new ServiceStateException('The snapshot name must start with a letter and may contain letters, digits, "-" and "_" (2 to 40 characters).');
        }
        $description = $description !== null ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $description)) : '';
        if (mb_strlen($description) > 200) {
            throw new ServiceStateException('The description may have at most 200 characters.');
        }

        // Serialised per server: two parallel requests cannot both pass the checks below.
        $taskId = $this->db->withLock('nebrix-snapshot-' . $service->id, 5, function () use ($service, $action, $name, $description, $actorId): int {
            $service = $this->services->find($service->id) ?? $service;
            $blocker = $this->blocker($service);
            if ($blocker !== null) {
                throw new ServiceStateException($blocker);
            }
            $existing = array_column($this->snapshots($service), null, 'name');
            if ($action === 'create') {
                if (isset($existing[$name])) {
                    throw new ServiceStateException('A snapshot with this name already exists.');
                }
                if (count($existing) >= $this->maxSnapshots($service)) {
                    throw new ServiceStateException('The maximum number of snapshots has been reached. Delete an old snapshot first.');
                }
            } elseif (!isset($existing[$name])) {
                throw new ServiceStateException('The selected snapshot does not exist (anymore).');
            } elseif ($action === 'rollback' && !$existing[$name]['restorable']) {
                throw new ServiceStateException(self::NOT_RESTORABLE);
            }

            $now = $this->clock->nowString();
            $taskId = $this->db->insert('nx_server_snapshot_tasks', [
                'service_id' => $service->id,
                'action' => $action,
                'snapshot' => $name,
                'description' => $action === 'create' && $description !== '' ? $description : null,
                'status' => 'queued',
                'requested_by' => $actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->jobs->dispatch(self::JOB_TYPE, ['task_id' => $taskId], self::JOB_TYPE . ':' . $service->id . ':' . $taskId);

            return $taskId;
        });
        $this->cache->forget($this->cacheKey($service->id));
        $this->audit->log($actorId, 'service.snapshot_' . $action . '_requested', 'service', $service->id, ['snapshot' => $name, 'task' => $taskId], $ip);

        return $taskId;
    }

    /**
     * Queue worker: runs or follows one task (idempotent; RetryLater while
     * Proxmox works on it).
     *
     * @throws RetryLaterException|IntegrationException
     */
    public function process(int $taskId): void
    {
        $task = $this->db->fetchOne('SELECT * FROM `nx_server_snapshot_tasks` WHERE `id` = ?', [$taskId]);
        if ($task === null || in_array($task['status'], ['done', 'failed'], true)) {
            return;
        }
        $service = $this->services->find((int) $task['service_id']);
        if ($service === null) {
            $this->finish($taskId, 'failed', 'The service no longer exists.');

            return;
        }
        [$client, $node, $vmid, $type] = $this->guest($service);

        if ($task['action'] === 'rollback' && $task['status'] === 'running') {
            $this->continueRollback($task, $service, $client, $node, $vmid, $type);

            return;
        }

        if ($task['status'] === 'running' && is_string($task['upid']) && $task['upid'] !== '') {
            $status = $client->taskStatus($node, $task['upid']);
            if ($status['status'] !== 'stopped') {
                throw new RetryLaterException('Waiting for the snapshot task.', 5);
            }
            $ok = $status['exitstatus'] === 'OK';
            $this->finish($taskId, $ok ? 'done' : 'failed', $ok ? null : 'Proxmox: ' . mb_substr((string) $status['exitstatus'], 0, 200));

            return;
        }

        // Queued: the server must still be active and no backup may run.
        if (!$service->isActive()) {
            $this->finish($taskId, 'failed', 'The server was being reinstalled or restored.');

            return;
        }
        if ($this->backupRunning($service)) {
            throw new RetryLaterException('Waiting for the running backup.', 30);
        }
        $name = (string) $task['snapshot'];
        if ($task['action'] === 'rollback') {
            $this->startRollback($taskId, $service, $client, $node, $vmid, $type, $name);

            return;
        }
        $upid = match ((string) $task['action']) {
            'create' => $client->createSnapshot($node, $type, $vmid, $name, (string) ($task['description'] ?? '')),
            'delete' => $client->deleteSnapshot($node, $type, $vmid, $name),
            default => throw new IntegrationException('Unknown snapshot action.'),
        };
        $this->db->update('nx_server_snapshot_tasks', ['status' => 'running', 'upid' => $upid, 'updated_at' => $this->clock->nowString()], ['id' => $taskId]);

        throw new RetryLaterException('Waiting for the snapshot task.', 5);
    }

    /**
     * The job failed for good (all attempts used): the task is marked failed.
     * A rollback that Proxmox may have executed is flagged for the staff: its
     * configuration was not reconciled, so the guest must stay stopped.
     */
    public function failed(int $taskId, string $error): void
    {
        $task = $this->db->fetchOne('SELECT * FROM `nx_server_snapshot_tasks` WHERE `id` = ?', [$taskId]);
        $service = $task !== null ? $this->services->find((int) $task['service_id']) : null;
        if ($task !== null && $service !== null && $task['action'] === 'rollback' && $task['status'] === 'running') {
            $guest = null;
            try {
                $guest = $this->guest($service);
            } catch (IntegrationException $exception) {
                $this->logger->error('Snapshot rollback: the guest could not be reached to keep it stopped', ['service' => $service->id, 'task' => $taskId, 'message' => $exception->getMessage()]);
            }
            $this->flagForReview($taskId, $service, $guest, $error);

            return;
        }
        $this->finish($taskId, 'failed', mb_substr($error, 0, 200));
    }

    /**
     * Staff: reconcile the configuration of a flagged rollback again. On
     * success the flag is cleared and the server can be started again.
     *
     * @throws IntegrationException when the configuration still cannot be reconciled
     */
    public function recheck(int $serviceId, int $taskId, int $staffId, ?string $ip): bool
    {
        $task = $this->db->fetchOne('SELECT * FROM `nx_server_snapshot_tasks` WHERE `id` = ? AND `service_id` = ? AND `needs_review` = 1', [$taskId, $serviceId]);
        $service = $this->services->find($serviceId);
        if ($task === null || $service === null) {
            return false;
        }
        try {
            $changed = $this->proxmox($service)->reconcileGuest($service);
        } catch (IntegrationException $exception) {
            $this->db->update('nx_server_snapshot_tasks', ['error' => mb_substr($exception->getMessage(), 0, 255), 'updated_at' => $this->clock->nowString()], ['id' => $taskId]);
            $this->logger->warning('Snapshot rollback check: the configuration still cannot be reconciled', ['service' => $serviceId, 'task' => $taskId, 'message' => $exception->getMessage()]);

            throw $exception;
        }
        $updated = $this->db->run(
            'UPDATE `nx_server_snapshot_tasks` SET `needs_review` = 0, `reviewed_by` = ?, `reviewed_at` = ?, `updated_at` = ? WHERE `id` = ? AND `needs_review` = 1',
            [$staffId, $this->clock->nowString(), $this->clock->nowString(), $taskId],
        )->rowCount() > 0;
        if ($updated && $this->reviewTasks($serviceId) === []) {
            $this->services->update($serviceId, ['last_error' => null]);
        }
        $this->audit->log($staffId, 'service.snapshot_rollback_checked', 'service', $serviceId, ['task' => $taskId, 'changed' => $changed], $ip);

        return $updated;
    }

    /**
     * Queued rollback: the snapshot must still exist and be restorable; the
     * guest is not started by Proxmox (the configuration is reconciled first).
     */
    private function startRollback(int $taskId, Service $service, ProxmoxClient $client, string $node, int $vmid, string $type, string $name): void
    {
        $snapshot = array_column($this->withRestorable($service, $client->snapshots($node, $type, $vmid)), null, 'name')[$name] ?? null;
        if ($snapshot === null) {
            $this->finish($taskId, 'failed', 'The snapshot no longer exists.');

            return;
        }
        if (!$snapshot['restorable']) {
            $this->finish($taskId, 'failed', 'The snapshot is older than the last package change or address removal.');

            return;
        }
        $running = ($client->status($node, $type, $vmid)['status'] ?? '') === 'running';
        $upid = $client->rollbackSnapshot($node, $type, $vmid, $name);
        $this->db->update('nx_server_snapshot_tasks', ['status' => 'running', 'phase' => 'rollback', 'restart' => $running ? 1 : 0, 'upid' => $upid, 'updated_at' => $this->clock->nowString()], ['id' => $taskId]);

        throw new RetryLaterException('Waiting for the snapshot rollback.', 5);
    }

    /**
     * Running rollback: wait for Proxmox, make sure the guest is stopped,
     * reconcile its configuration with the panel, then start it again if it
     * was running before.
     *
     * @param array<string, mixed> $task
     *
     * @throws RetryLaterException|IntegrationException
     */
    private function continueRollback(array $task, Service $service, ProxmoxClient $client, string $node, int $vmid, string $type): void
    {
        $taskId = (int) $task['id'];
        $phase = (string) ($task['phase'] ?? 'rollback');
        $rollbackError = null;
        if ($phase === 'rollback' || $phase === 'stop') {
            $status = $client->taskStatus($node, (string) $task['upid']);
            if ($status['status'] !== 'stopped') {
                throw new RetryLaterException($phase === 'stop' ? 'Waiting for the server to stop.' : 'Waiting for the snapshot rollback.', 5);
            }
            if ($phase === 'rollback' && $status['exitstatus'] !== 'OK') {
                $rollbackError = 'Proxmox: ' . mb_substr((string) $status['exitstatus'], 0, 200);
            }
        }

        if ($phase !== 'reconciled') {
            $running = ($client->status($node, $type, $vmid)['status'] ?? '') === 'running';
            if ($running && $rollbackError === null) {
                if ($phase === 'stop') {
                    $this->flagForReview($taskId, $service, [$client, $node, $vmid, $type], 'The server did not stop after the rollback.');

                    return;
                }
                // The restored configuration must not stay active: stop first, then reconcile. (A rollback
                // queued before this check existed was started by Proxmox: it is started again afterwards.)
                $upid = $client->power($node, $type, $vmid, 'stop');
                $this->db->update('nx_server_snapshot_tasks', ['phase' => 'stop', 'upid' => $upid, 'updated_at' => $this->clock->nowString()] + ($task['phase'] === null ? ['restart' => 1] : []), ['id' => $taskId]);

                throw new RetryLaterException('Waiting for the server to stop.', 5);
            }
            try {
                // A failed rollback may have restored the configuration partly: reconciled as well.
                $this->proxmox($service)->reconcileGuest($service);
            } catch (IntegrationException $exception) {
                $this->flagForReview($taskId, $service, [$client, $node, $vmid, $type], $exception->getMessage());

                return;
            }
            if ($rollbackError !== null) {
                $this->finish($taskId, 'failed', $rollbackError);

                return;
            }
            $this->db->update('nx_server_snapshot_tasks', ['phase' => 'reconciled', 'updated_at' => $this->clock->nowString()], ['id' => $taskId]);
        }

        if ((int) $task['restart'] === 1) {
            $client->power($node, $type, $vmid, 'start');
        }
        $this->finish($taskId, 'done', null);
    }

    /**
     * The configuration after a rollback could not be reconciled: the guest
     * is kept stopped (best effort), the task fails and is flagged for the
     * staff, and the service shows the reason on the admin page.
     *
     * @param array{0: ProxmoxClient, 1: string, 2: int, 3: string}|null $guest
     */
    private function flagForReview(int $taskId, Service $service, ?array $guest, string $reason): void
    {
        if ($guest !== null) {
            [$client, $node, $vmid, $type] = $guest;
            try {
                if (($client->status($node, $type, $vmid)['status'] ?? '') === 'running') {
                    $client->power($node, $type, $vmid, 'stop');
                }
            } catch (IntegrationException $exception) {
                $this->logger->error('Snapshot rollback: the server could not be stopped', ['service' => $service->id, 'task' => $taskId, 'message' => $exception->getMessage()]);
            }
        }
        $now = $this->clock->nowString();
        $this->db->run(
            "UPDATE `nx_server_snapshot_tasks` SET `status` = 'failed', `needs_review` = 1, `error` = ?, `updated_at` = ?, `finished_at` = ? WHERE `id` = ? AND `status` IN ('queued', 'running')",
            [mb_substr($reason, 0, 255), $now, $now, $taskId],
        );
        $this->services->update($service->id, ['last_error' => mb_substr('Snapshot rollback: the configuration could not be reconciled with the panel; the server stays stopped until it has been checked (Server tools). ' . $reason, 0, 1000)]);
        $this->cache->forget($this->cacheKey($service->id));
        $this->logger->error('Snapshot rollback: configuration not reconciled, server kept stopped for a staff check', ['service' => $service->id, 'task' => $taskId, 'reason' => $reason]);
        $this->audit->log(null, 'service.snapshot_rollback_review', 'service', $service->id, ['task' => $taskId, 'reason' => mb_substr($reason, 0, 255)]);
    }

    /**
     * @param list<array{name: string, description: string, snaptime: int, parent: string|null}> $snapshots
     * @return list<array{name: string, description: string, snaptime: int, parent: string|null, restorable: bool}>
     */
    private function withRestorable(Service $service, array $snapshots): array
    {
        $fresh = $this->services->find($service->id) ?? $service;

        return array_map(static fn (array $snapshot): array => $snapshot + ['restorable' => SnapshotLocks::restorable($fresh, $snapshot)], $snapshots);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function openTask(int $serviceId): ?array
    {
        return $this->db->fetchOne("SELECT * FROM `nx_server_snapshot_tasks` WHERE `service_id` = ? AND `status` IN ('queued', 'running') ORDER BY `id` LIMIT 1", [$serviceId]);
    }

    private function finish(int $taskId, string $status, ?string $error): void
    {
        $now = $this->clock->nowString();
        $this->db->run(
            "UPDATE `nx_server_snapshot_tasks` SET `status` = ?, `error` = ?, `updated_at` = ?, `finished_at` = ? WHERE `id` = ? AND `status` IN ('queued', 'running')",
            [$status, $error, $now, $now, $taskId],
        );
        $serviceId = $this->db->fetchValue('SELECT `service_id` FROM `nx_server_snapshot_tasks` WHERE `id` = ?', [$taskId]);
        if ($serviceId !== null) {
            $this->cache->forget($this->cacheKey((int) $serviceId));
        }
    }

    /** @throws IntegrationException */
    private function backupRunning(Service $service): bool
    {
        $upid = $service->remote['backup_upid'] ?? null;
        if (!is_string($upid) || $upid === '') {
            return false;
        }
        [$client, $node] = $this->guest($service);

        return $client->taskStatus($node, $upid)['status'] !== 'stopped';
    }

    private function cacheKey(int $serviceId): string
    {
        return 'server-snapshots:' . $serviceId;
    }

    /** @throws IntegrationException */
    private function proxmox(Service $service): ProxmoxProvisioner
    {
        $provisioner = $this->provisioners->for($service->category);
        if (!$provisioner instanceof ProxmoxProvisioner) {
            throw new IntegrationException('Snapshots are only available for Proxmox servers.');
        }

        return $provisioner;
    }

    /**
     * @return array{0: ProxmoxClient, 1: string, 2: int, 3: string}
     *
     * @throws IntegrationException
     */
    private function guest(Service $service): array
    {
        return $this->proxmox($service)->verifiedGuest($service);
    }
}
