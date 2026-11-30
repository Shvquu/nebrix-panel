<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Audit\AuditLogger;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Live\LiveStatus;
use Nebrix\Live\TrackedTasks;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Queue\JobQueue;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Psr\Log\LoggerInterface;

/**
 * "Change software" of a game server: switches the server to another
 * active variant of its game (e.g. Paper → Forge) and reinstalls it.
 *
 * A request is recorded (nx_game_software_changes), followed as a task of
 * the live status (nx_service_tasks, kind "software_change") and applied
 * by a queued job: PATCH /api/application/servers/{id}/startup with the
 * variant's egg, its startup command, image and the egg defaults plus the
 * game's (with the game's egg) and the product's values, then POST
 * /api/application/servers/{id}/reinstall. The scheduler (live.tasks)
 * sees the end of the reinstall. Refused while another task of the
 * service runs; the variant must fit the server's memory.
 */
class SoftwareChangeService
{
    public const JOB = 'game.software_change';

    /** Startup variables that belong to one server software and are never carried over (MC_VERSION, BUILD_NUMBER, SERVER_JARFILE, …). */
    private const SOFTWARE_SPECIFIC = '/(^|_)(VERSION|BUILD|JARFILE|JAR|DOWNLOAD|DL|INSTALLER|LOADER|MODPACK|BRANCH|STARTUP)(_|$)/i';

    /** States of a change that still runs (also blocks package changes and destructive actions). */
    public const OPEN = ['queued', 'applying', 'egg_applied', 'reinstalling'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly GameRepository $games,
        private readonly GameVariantRepository $variants,
        private readonly IntegrationManager $integrations,
        private readonly ServiceRepository $services,
        private readonly JobQueue $jobs,
        private readonly TrackedTasks $tasks,
        private readonly LiveStatus $live,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the server software of the service can be changed at all
     * (a set-up game server of a game with server software, whose product
     * does not set its own egg).
     */
    public function supports(Service $service): bool
    {
        $gameId = (int) ($service->attributes['game_id'] ?? 0);

        return $service->category === 'minecraft' && $service->isActive() && $gameId > 0 && $service->integrationId !== null
            && (int) $service->remote('server_id', 0) > 0 && (int) $service->config('egg_id', 0) <= 0
            && $this->choices($service) !== [];
    }

    /**
     * The variant the service runs (null: set up before it had one – the game's egg).
     *
     * @return array<string, mixed>|null
     */
    public function current(Service $service): ?array
    {
        $id = (int) ($service->attributes['game_variant_id'] ?? 0);

        return $id > 0 ? $this->variants->find($id) : null;
    }

    /**
     * Variants the service can switch to: active, egg available, of its
     * game and panel, fitting its memory – without the current one (unless
     * the server needs a repair, see needsRepair()).
     *
     * @return list<array<string, mixed>>
     */
    public function choices(Service $service): array
    {
        $gameId = (int) ($service->attributes['game_id'] ?? 0);
        if ($gameId <= 0 || $service->integrationId === null) {
            return [];
        }
        // The current variant is offered again only to repair a server whose last change failed after the new egg was applied.
        $current = $this->needsRepair($service) ? 0 : (int) ($service->attributes['game_variant_id'] ?? 0);
        $variants = VariantOffer::withMemory($this->variants->active($gameId, $service->integrationId), (int) $service->config('memory_mb', 0));

        return array_values(array_filter($variants, static fn (array $variant): bool => (int) $variant['id'] !== $current));
    }

    /**
     * Why a change cannot start now (null = it can): another task of the
     * service runs (setup, backup, restore, an earlier software change) or
     * a package change is open – also one waiting for its payment or
     * scheduled for the end of the term, whose memory could end below the
     * minimum of the new software.
     */
    public function blocker(Service $service): ?string
    {
        if (!$service->isActive()) {
            return 'The server software can only be changed while the server is active.';
        }
        $packageChange = $this->db->fetchValue("SELECT COUNT(*) FROM `nx_service_changes` WHERE `service_id` = ? AND `status` IN ('pending_payment', 'scheduled', 'queued')", [$service->id]);
        if ((int) $packageChange > 0) {
            return 'A package change of this server is still open. Please wait until it has been applied or take it back first.';
        }
        // Tasks waiting for a payment or scheduled for the end of the term do not run yet.
        $running = array_filter($this->live->forService($service->id)['tasks'] ?? [], static fn (array $task): bool => in_array($task['state'] ?? '', ['queued', 'running', 'finishing'], true));
        if ($this->running($service) || $running !== []) {
            return 'Another task of this server is still running. Please wait until it has finished.';
        }

        return null;
    }

    /**
     * Recent changes of a service (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function history(Service $service, int $limit = 5): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_game_software_changes` WHERE `service_id` = ? ORDER BY `id` DESC LIMIT ' . max(1, min(50, $limit)), [$service->id]);
    }

    /**
     * Requests a change to another variant (validated against choices()).
     *
     * @throws ServiceStateException with a message for the user
     */
    public function request(Service $service, int $variantId, ?int $actorId, bool $staff, ?string $ip): int
    {
        if (!$this->supports($service)) {
            throw new ServiceStateException('The server software of this server cannot be changed.');
        }
        $variant = null;
        foreach ($this->choices($service) as $choice) {
            if ((int) $choice['id'] === $variantId) {
                $variant = $choice;
            }
        }
        if ($variant === null) {
            throw new ServiceStateException('Choose one of the offered server software variants.');
        }

        $changeId = $this->db->transaction(function () use ($service, $variant, $actorId, $staff): int {
            // One change at a time: the service row serializes concurrent requests.
            $this->db->fetchValue('SELECT `id` FROM `nx_services` WHERE `id` = ? FOR UPDATE', [$service->id]);
            $blocker = $this->blocker($service);
            if ($blocker !== null) {
                throw new ServiceStateException($blocker);
            }
            $now = $this->clock->nowString();
            $current = $this->current($service);
            $id = $this->db->insert('nx_game_software_changes', [
                'service_id' => $service->id,
                'from_variant_id' => $current !== null ? (int) $current['id'] : null,
                'to_variant_id' => (int) $variant['id'],
                'from_name' => $service->attributes['game_variant_name'] ?? ($current['name'] ?? null),
                'to_name' => mb_substr((string) $variant['name'], 0, 100),
                'status' => 'queued',
                'requested_by' => $actorId,
                'by_staff' => $staff ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->tasks->start($service, 'software_change', $actorId);
            $this->jobs->dispatch(self::JOB, ['change_id' => $id], self::JOB . ':' . $id, 3);

            return $id;
        });
        $this->audit->log($actorId, 'service.software_change_requested', 'service', $service->id, [
            'change' => $changeId, 'from' => $service->attributes['game_variant_name'] ?? null, 'to' => (string) $variant['name'], 'egg' => (int) $variant['egg_id'], 'staff' => $staff,
        ], $ip);

        return $changeId;
    }

    /**
     * Applies a change (job) in two recorded steps, so a retry never repeats
     * a step that already reached the panel:
     *
     * 1. queued/applying → egg_applied: PATCH startup (new egg, startup,
     *    image, variables). In the same moment the service records the new
     *    variant – it is what the server in Pterodactyl now has.
     * 2. egg_applied → reinstalling: POST reinstall (a retry after a failed
     *    reinstall only repeats this step).
     *
     * Every status change only moves forward from the expected previous
     * status: a change that was given up meanwhile (scheduler expiry,
     * failure) is never revived.
     *
     * @throws IntegrationException (retried by the queue)
     * @throws PermanentJobFailure
     */
    public function apply(int $changeId): void
    {
        $change = $this->db->fetchOne('SELECT * FROM `nx_game_software_changes` WHERE `id` = ?', [$changeId]) ?? throw new PermanentJobFailure('Software change not found.');
        if (!in_array($change['status'], ['queued', 'applying', 'egg_applied'], true)) {
            return;
        }
        $service = $this->services->find((int) $change['service_id']) ?? throw new PermanentJobFailure('Service not found.');
        $variant = $change['to_variant_id'] !== null ? $this->variants->find((int) $change['to_variant_id']) : null;
        $serverId = (int) $service->remote('server_id', 0);
        if ($variant === null || !$service->isActive() || $service->integrationId === null || $serverId <= 0) {
            throw new PermanentJobFailure('The server or the server software is no longer available.');
        }

        if ($change['status'] !== 'egg_applied') {
            // Checked again when the job runs: the variant must still be offered for this server – nothing is sent otherwise.
            if (!self::fits($variant, $service)) {
                throw new PermanentJobFailure('The server or the server software is no longer available.');
            }
            if (!$this->advance($changeId, ['queued', 'applying'], 'applying')) {
                return;
            }
            $client = $this->integrations->pterodactyl($this->integrations->get($service->integrationId));
            $gameId = (int) ($service->attributes['game_id'] ?? 0);
            $settings = GameServerSettings::resolve($service->config, $this->games->find($gameId), $variant);
            $egg = $client->egg($settings['nest_id'], $settings['egg_id']);
            $image = $settings['docker_image'] !== '' ? $settings['docker_image'] : $egg['docker_image'];
            // Egg defaults ← values the customer set that the new software shares ← the game's (with the game's egg)
            // and the product's values – only variables the egg has.
            $kept = self::keptVariables($egg, $client->server($serverId)['container']['environment'] ?? []);
            $environment = array_merge($egg['variables'], $kept, array_intersect_key($settings['environment'], $egg['variables']));
            $client->updateStartup($serverId, $settings['egg_id'], $egg['startup'], $image, $environment);

            // The server now has the new egg: the service records it, whatever happens to the reinstall.
            $advanced = $this->db->transaction(function () use ($service, $variant, $changeId): bool {
                $this->services->update($service->id, ['game_variant_id' => (int) $variant['id'], 'game_variant_name' => mb_substr((string) $variant['name'], 0, 100)]);

                return $this->advance($changeId, ['applying'], 'egg_applied');
            });
            $this->audit->log($change['requested_by'] !== null ? (int) $change['requested_by'] : null, 'service.software_changed', 'service', $service->id, [
                'change' => $changeId, 'from' => $change['from_name'], 'to' => (string) $variant['name'], 'egg' => $settings['egg_id'], 'image' => $image,
                'kept_variables' => array_keys($kept),
            ]);
            if (!$advanced) {
                $this->logger->warning('Software change ended while the new egg was applied; the server was not reinstalled', ['change' => $changeId, 'service' => $service->id]);

                return;
            }
        } else {
            $client = $this->integrations->pterodactyl($this->integrations->get($service->integrationId));
        }

        $client->reinstallServer($serverId);
        $this->advance($changeId, ['egg_applied'], 'reinstalling');
    }

    /**
     * Startup variables of the server that are kept with the new software:
     * the current value of every variable that the new egg has under the
     * same name and lets the customer edit (e.g. server name, passwords,
     * player limit) – except software-specific ones (versions, builds, JAR
     * files, downloads, loaders, modpacks), which get the defaults of the
     * new egg. Values are never logged.
     *
     * @param array{variables: array<string, string>, editable: list<string>} $egg the new egg
     * @param mixed $current environment of the server (Application API)
     * @return array<string, string>
     */
    public static function keptVariables(array $egg, mixed $current): array
    {
        if (!is_array($current)) {
            return [];
        }
        $kept = [];
        foreach ($egg['editable'] as $name) {
            $value = $current[$name] ?? null;
            if (!array_key_exists($name, $egg['variables']) || !is_scalar($value) || (string) $value === '' || preg_match(self::SOFTWARE_SPECIFIC, $name) === 1) {
                continue;
            }
            $kept[$name] = mb_substr((string) $value, 0, 191);
        }

        return $kept;
    }

    /**
     * The job finally failed: the change and its task end as failed
     * (details for staff only, logged and audit-logged). When the new egg
     * had already been applied, the service keeps the new variant (it is
     * what the server has) and the same software can be chosen again to
     * repair the server (reinstall).
     */
    public function failed(int $changeId, string $error): void
    {
        $now = $this->clock->nowString();
        $change = $this->db->fetchOne('SELECT `service_id`, `status`, `to_name` FROM `nx_game_software_changes` WHERE `id` = ?', [$changeId]);
        $ended = $this->db->run(
            "UPDATE `nx_game_software_changes` SET `status` = 'failed', `error` = ?, `updated_at` = ?, `finished_at` = ? WHERE `id` = ? AND `status` IN ('queued', 'applying', 'egg_applied')",
            [mb_substr($error, 0, 500), $now, $now, $changeId],
        )->rowCount() > 0;
        if ($change === null) {
            return;
        }
        $this->db->run("UPDATE `nx_service_tasks` SET `status` = 'failed', `updated_at` = ?, `finished_at` = ? WHERE `service_id` = ? AND `kind` = 'software_change' AND `status` = 'running'", [$now, $now, (int) $change['service_id']]);
        $this->logger->error('Game server software change failed', ['change' => $changeId, 'service' => (int) $change['service_id'], 'step' => $change['status'], 'message' => $error]);
        if ($ended) {
            $this->audit->log(null, 'service.software_change_failed', 'service', (int) $change['service_id'], [
                'change' => $changeId, 'to' => (string) $change['to_name'], 'egg_applied' => $change['status'] === 'egg_applied', 'error' => mb_substr($error, 0, 200),
            ]);
        }
    }

    /**
     * Whether the server needs a repair: the last change applied the egg of
     * the current variant but did not finish (the reinstall failed).
     */
    public function needsRepair(Service $service): bool
    {
        $last = $this->db->fetchOne('SELECT `to_variant_id`, `status` FROM `nx_game_software_changes` WHERE `service_id` = ? ORDER BY `id` DESC LIMIT 1', [$service->id]);

        return $last !== null && $last['status'] === 'failed' && (int) $last['to_variant_id'] > 0
            && (int) $last['to_variant_id'] === (int) ($service->attributes['game_variant_id'] ?? 0);
    }

    /**
     * Moves a change from one of the expected states to the next one.
     *
     * @param list<string> $from
     * @return bool false when the change was not in one of them
     */
    private function advance(int $changeId, array $from, string $to): bool
    {
        return $this->db->run(
            'UPDATE `nx_game_software_changes` SET `status` = ?, `error` = NULL, `updated_at` = ? WHERE `id` = ? AND `status` IN (' . implode(', ', array_fill(0, count($from), '?')) . ')',
            [$to, $this->clock->nowString(), $changeId, ...$from],
        )->rowCount() > 0;
    }

    /**
     * Whether a variant can run on a service: same game and panel, active,
     * its egg still in Pterodactyl, and the server has its minimum memory.
     *
     * @param array<string, mixed> $variant
     */
    private static function fits(array $variant, Service $service): bool
    {
        return (int) $variant['game_id'] === (int) ($service->attributes['game_id'] ?? 0)
            && (int) ($variant['integration_id'] ?? 0) === (int) $service->integrationId
            && (int) $variant['active'] === 1 && (int) $variant['available'] === 1
            && (int) ($variant['min_memory_mb'] ?? 0) <= (int) $service->config('memory_mb', 0);
    }

    /** Whether a change of the service still runs. */
    public function running(Service $service): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_game_software_changes` WHERE `service_id` = ? AND `status` IN (\'' . implode("', '", self::OPEN) . '\')', [$service->id]) > 0;
    }
}
