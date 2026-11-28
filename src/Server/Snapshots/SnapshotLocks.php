<?php

declare(strict_types=1);

namespace Nebrix\Server\Snapshots;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\Proxmox\ProxmoxClient;
use Nebrix\Service\Service;
use Psr\Log\LoggerInterface;

/**
 * Snapshots that may no longer be restored.
 *
 * A snapshot contains the guest configuration of its time (CPU, memory,
 * network interfaces with their addresses and rate limits). After a package
 * change or the removal of an additional address, the snapshots that exist
 * at that moment are marked as not restorable: their names and creation
 * times are stored with the service (remote "snapshot_locks"), together
 * with the time of the event (remote "snapshot_barrier", panel clock).
 * A snapshot is restorable only when it is not marked and was created after
 * the latest event. Rollbacks reconcile the configuration in any case; this
 * is the second line of defence.
 */
class SnapshotLocks
{
    private const MAX_ENTRIES = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Marks the current snapshots of the guest as not restorable. The listing
     * is best effort: without it the time barrier still applies.
     */
    public function lockCurrent(Service $service, ProxmoxClient $client, string $node, string $type, int $vmid, string $reason): void
    {
        $snapshots = null;
        try {
            $snapshots = $client->snapshots($node, $type, $vmid);
        } catch (IntegrationException $exception) {
            $this->logger->warning('Snapshots could not be listed to lock them; the time barrier applies', ['service' => $service->id, 'reason' => $reason, 'message' => $exception->getMessage()]);
        }
        $this->lock($service->id, $snapshots ?? [], $reason);
    }

    /**
     * @param list<array{name: string, snaptime: int}> $snapshots
     */
    public function lock(int $serviceId, array $snapshots, string $reason): void
    {
        $this->db->transaction(function () use ($serviceId, $snapshots): void {
            $current = $this->db->fetchValue('SELECT `remote` FROM `nx_services` WHERE `id` = ? FOR UPDATE', [$serviceId]);
            $remote = is_string($current) ? (json_decode($current, true) ?: []) : [];
            $locks = is_array($remote['snapshot_locks'] ?? null) ? array_values(array_filter($remote['snapshot_locks'], 'is_string')) : [];
            foreach ($snapshots as $snapshot) {
                $locks[] = self::key($snapshot);
            }
            $remote['snapshot_locks'] = array_slice(array_values(array_unique($locks)), -self::MAX_ENTRIES);
            $remote['snapshot_barrier'] = $this->clock->now()->getTimestamp();
            $this->db->update('nx_services', [
                'remote' => json_encode($remote, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => $this->clock->nowString(),
            ], ['id' => $serviceId]);
        });
        $this->logger->info('Existing snapshots marked as not restorable', ['service' => $serviceId, 'reason' => $reason, 'snapshots' => count($snapshots)]);
    }

    /**
     * @param array{name: string, snaptime: int} $snapshot
     */
    public static function restorable(Service $service, array $snapshot): bool
    {
        $barrier = (int) ($service->remote['snapshot_barrier'] ?? 0);
        if ($barrier > 0 && (int) $snapshot['snaptime'] <= $barrier) {
            return false;
        }
        $locks = $service->remote['snapshot_locks'] ?? [];

        return !is_array($locks) || !in_array(self::key($snapshot), $locks, true);
    }

    /**
     * @param array{name: string, snaptime: int} $snapshot
     */
    private static function key(array $snapshot): string
    {
        return $snapshot['name'] . '@' . (int) $snapshot['snaptime'];
    }
}
