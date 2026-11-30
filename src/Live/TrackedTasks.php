<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Psr\Log\LoggerInterface;

/**
 * Long-running remote tasks the panel starts without a local state
 * machine: backups (Proxmox vzdump, Pterodactyl) and backup restores on
 * Pterodactyl. A row is written when the action starts; the scheduler
 * (task live.tasks, every minute) asks the remote system whether it has
 * finished. The live status shows running rows as progress. Rows that run
 * longer than MAX_HOURS are given up ("expired").
 */
class TrackedTasks
{
    public const MAX_HOURS = 6;

    /** Category => kinds that can be tracked. */
    private const SUPPORTED = [
        'vps' => ['backup_create'],
        'lxc' => ['backup_create'],
        'minecraft' => ['backup_create', 'backup_restore', 'software_change'],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly IntegrationManager $integrations,
        private readonly ServiceRepository $services,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Service $service, string $kind): bool
    {
        return $service->integrationId !== null && in_array($kind, self::SUPPORTED[$service->category] ?? [], true);
    }

    /** Records a started task (an older running task of the same kind is superseded). */
    public function start(Service $service, string $kind, ?int $actorId): void
    {
        if (!$this->supports($service, $kind)) {
            return;
        }
        $now = $this->clock->nowString();
        $this->db->run("UPDATE `nx_service_tasks` SET `status` = 'done', `updated_at` = ?, `finished_at` = ? WHERE `service_id` = ? AND `kind` = ? AND `status` = 'running'", [$now, $now, $service->id, $kind]);
        $this->db->insert('nx_service_tasks', [
            'service_id' => $service->id,
            'kind' => $kind,
            'status' => 'running',
            'requested_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Checks the running tasks (scheduler).
     *
     * @return int number of tasks that ended
     */
    public function poll(int $limit = 100): int
    {
        $ended = 0;
        $now = $this->clock->now();
        foreach ($this->db->fetchAll("SELECT `id`, `service_id`, `kind`, `created_at` FROM `nx_service_tasks` WHERE `status` = 'running' ORDER BY `id` LIMIT " . max(1, $limit)) as $task) {
            $service = $this->services->find((int) $task['service_id']);
            $expired = strtotime((string) $task['created_at'] . ' UTC') < $now->getTimestamp() - self::MAX_HOURS * 3600;
            $result = null;
            if ($service === null || $expired || !in_array($service->status, [Service::STATUS_ACTIVE, Service::STATUS_PROVISIONING], true)) {
                $result = 'expired';
            } else {
                try {
                    $done = $this->check($service, (string) $task['kind']);
                    $result = $done === null ? null : ($done ? 'done' : 'failed');
                } catch (IntegrationException $exception) {
                    // Checked again on the next run; the remote system may be briefly unreachable.
                    $this->logger->notice('Task state could not be read', ['service' => $service->id, 'task' => (int) $task['id'], 'message' => $exception->getMessage()]);
                }
            }

            $stamp = $now->format('Y-m-d H:i:s');
            if ($result === 'expired' && $task['kind'] === 'software_change') {
                // A software change that never finished (or whose service ended) is given up as well.
                $this->db->run("UPDATE `nx_game_software_changes` SET `status` = 'failed', `error` = 'Gave up waiting for the reinstall.', `updated_at` = ?, `finished_at` = ? WHERE `service_id` = ? AND `status` IN ('queued', 'applying', 'egg_applied', 'reinstalling')", [$stamp, $stamp, (int) $task['service_id']]);
            }
            if ($result === null) {
                $this->db->update('nx_service_tasks', ['checked_at' => $stamp], ['id' => (int) $task['id']]);
                continue;
            }
            $this->db->run(
                "UPDATE `nx_service_tasks` SET `status` = ?, `checked_at` = ?, `updated_at` = ?, `finished_at` = ? WHERE `id` = ? AND `status` = 'running'",
                [$result, $stamp, $stamp, $stamp, (int) $task['id']],
            );
            $ended++;
        }

        return $ended;
    }

    /**
     * @return bool|null null while the task runs, true when it succeeded, false when it failed
     *
     * @throws IntegrationException
     */
    private function check(Service $service, string $kind): ?bool
    {
        $integration = $this->integrations->get((int) $service->integrationId);
        if ($service->category === 'minecraft') {
            $client = $this->integrations->pterodactyl($integration);
            $identifier = (string) $service->remote('identifier', '');
            if ($identifier === '') {
                return true;
            }
            if ($kind === 'backup_restore') {
                return \Nebrix\Integration\Pterodactyl\PterodactylClient::taskOutcome($client->serverStatus($identifier));
            }
            if ($kind === 'software_change') {
                return $this->softwareChange($service, $client);
            }
            $latest = null;
            foreach ($client->backups($identifier) as $backup) {
                if (!$backup['completed']) {
                    return null;
                }
                if ($latest === null || strcmp($backup['created_at'], $latest['created_at']) > 0) {
                    $latest = $backup;
                }
            }

            return $latest === null || $latest['successful'];
        }

        // Proxmox: the vzdump task recorded by the provisioner.
        $upid = $service->remote('backup_upid');
        $node = $service->remote('node');
        if (!is_string($upid) || $upid === '' || !is_string($node) || $node === '') {
            return true;
        }
        $status = $this->integrations->proxmox($integration)->taskStatus($node, $upid);
        if ($status['status'] !== 'stopped') {
            return null;
        }

        return $status['exitstatus'] === 'OK';
    }

    /**
     * State of a server software change (nx_game_software_changes): running
     * while the job has not applied it, then while Pterodactyl reports the
     * reinstall (Application API, no client key needed). The change row
     * ends with the task.
     *
     * @throws IntegrationException
     */
    private function softwareChange(Service $service, \Nebrix\Integration\Pterodactyl\PterodactylClient $client): ?bool
    {
        $change = $this->db->fetchOne('SELECT `id`, `status` FROM `nx_game_software_changes` WHERE `service_id` = ? ORDER BY `id` DESC LIMIT 1', [$service->id]);
        if ($change === null || $change['status'] === 'done') {
            return true;
        }
        if ($change['status'] === 'failed') {
            return false;
        }
        if ($change['status'] !== 'reinstalling') {
            return null;
        }
        $status = $client->server((int) $service->remote('server_id', 0))['status'] ?? null;
        // Still installing, or a state that says nothing about the reinstall: keep waiting (the expiry ends it).
        $done = \Nebrix\Integration\Pterodactyl\PterodactylClient::taskOutcome(is_string($status) ? $status : null);
        if ($done === null) {
            return null;
        }
        $now = $this->clock->nowString();
        $this->db->run(
            "UPDATE `nx_game_software_changes` SET `status` = ?, `error` = ?, `updated_at` = ?, `finished_at` = ? WHERE `id` = ? AND `status` = 'reinstalling'",
            [$done ? 'done' : 'failed', $done ? null : 'The reinstall failed in Pterodactyl.', $now, $now, (int) $change['id']],
        );
        if (!$done) {
            $this->logger->warning('The reinstall after a software change failed in Pterodactyl', ['service' => $service->id, 'change' => (int) $change['id'], 'status' => $status]);
        }

        return $done;
    }

    /** Removes finished tasks after 30 days (scheduler). */
    public function prune(): int
    {
        return $this->db->run("DELETE FROM `nx_service_tasks` WHERE `status` <> 'running' AND `updated_at` < ?", [$this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s')])->rowCount();
    }
}
