<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Cache\SecureCache;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\Integration;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Integration\IntegrationType;
use Nebrix\Security\ValidationException;
use Psr\Log\LoggerInterface;

/**
 * Loads the eggs of a Pterodactyl panel for the server software of a game
 * (Admin → Games), saves the eggs staff chose as variants and refreshes
 * them from the panel ("Sync again").
 *
 * Egg listings are cached for a short time (SecureCache), so loading the
 * list and saving the choice ask the panel once. Eggs are always taken from
 * the panel (or its cached listing), never from the form: the form only
 * chooses among them.
 */
class GameVariantService
{
    private const CACHE_SECONDS = 300;

    public function __construct(
        private readonly IntegrationRepository $integrationRepository,
        private readonly IntegrationManager $integrations,
        private readonly GameVariantRepository $variants,
        private readonly SecureCache $cache,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly Connection $db,
    ) {
    }

    /**
     * Enabled Pterodactyl integrations: ID => name.
     *
     * @return array<int, string>
     */
    public function panels(): array
    {
        $panels = [];
        foreach ($this->integrationRepository->listing(IntegrationType::PTERODACTYL) as $row) {
            if ((bool) $row['is_enabled']) {
                $panels[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $panels;
    }

    public function panel(int $id): ?Integration
    {
        $integration = $this->integrationRepository->find($id);

        return $integration !== null && $integration->type === IntegrationType::PTERODACTYL && $integration->enabled ? $integration : null;
    }

    /**
     * Major version of the panel (1 = nests, 2 = eggs without nests).
     *
     * @throws IntegrationException
     */
    public function generation(Integration $integration): int
    {
        $key = 'ptero-generation:' . $integration->id;
        $cached = $this->cache->get($key);
        if ($cached === '1' || $cached === '2') {
            return (int) $cached;
        }
        $generation = $this->integrations->pterodactyl($integration)->generation();
        $this->cache->put($key, (string) $generation, self::CACHE_SECONDS);

        return $generation;
    }

    /**
     * Nests of a 1.x panel: ID => name.
     *
     * @return array<int, string>
     *
     * @throws IntegrationException
     */
    public function nests(Integration $integration): array
    {
        $key = 'ptero-nests:' . $integration->id;
        $decoded = json_decode((string) $this->cache->get($key), true);
        if (is_array($decoded)) {
            return array_map('strval', $decoded);
        }
        $nests = [];
        foreach ($this->integrations->pterodactyl($integration)->nests() as $nest) {
            if ((int) ($nest['id'] ?? 0) > 0) {
                $nests[(int) $nest['id']] = mb_substr((string) ($nest['name'] ?? ''), 0, 191);
            }
        }
        $this->cache->put($key, json_encode($nests, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::CACHE_SECONDS);

        return $nests;
    }

    /**
     * Eggs of a panel (1.x: of one nest), optionally only those whose name
     * or description contains a text. Cached briefly unless $fresh.
     *
     * @return list<array{id: int, nest_id: int|null, name: string, description: string, docker_images: array<string, string>, startup: string, variables: list<array{env: string, name: string, default: string}>}>
     *
     * @throws IntegrationException
     */
    public function eggs(Integration $integration, ?int $nestId, string $search = '', bool $fresh = false): array
    {
        $key = 'ptero-eggs:' . $integration->id . ':' . ($nestId ?? 0);
        $decoded = $fresh ? null : json_decode((string) $this->cache->get($key), true);
        if (is_array($decoded)) {
            /** @var list<array{id: int, nest_id: int|null, name: string, description: string, docker_images: array<string, string>, startup: string, variables: list<array{env: string, name: string, default: string}>}> $eggs */
            $eggs = $decoded;
        } else {
            $eggs = $this->integrations->pterodactyl($integration)->eggCatalog($this->generation($integration) === 2 ? null : $nestId);
            $this->cache->put($key, json_encode($eggs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::CACHE_SECONDS);
        }
        $search = mb_strtolower(trim($search));
        if ($search === '') {
            return $eggs;
        }

        return array_values(array_filter($eggs, static fn (array $egg): bool => str_contains(mb_strtolower($egg['name'] . ' ' . $egg['description']), $search)));
    }

    /**
     * Saves the choice of the server software form. Rows are keyed
     * "<integration>-<egg>"; ticked rows become (or stay) active variants,
     * existing variants that are not ticked are deactivated (never
     * deleted). New eggs are read from the panel's listing again. Every row
     * is checked first; the changes are written in one transaction, so a
     * refused row changes nothing.
     *
     * @param array<string, array{offered: bool, name: string|null, description: string|null, sort: int|null, min_memory_gb: int|null, docker_image: string|null, mod_loader: string|null, nest: int|null}> $rows
     * @return array{created: int, updated: int, deactivated: int}
     *
     * @throws ValidationException
     * @throws IntegrationException
     */
    public function saveSelection(int $gameId, array $rows, ?string $defaultKey): array
    {
        $now = $this->clock->nowString();
        // 1. Check every row (and read new eggs from the panel) before anything is written.
        $plan = [];
        foreach ($rows as $key => $row) {
            if (preg_match('/^(\d{1,10})-(\d{1,10})$/', $key, $match) !== 1) {
                continue;
            }
            [$integrationId, $eggId] = [(int) $match[1], (int) $match[2]];
            if ($integrationId === 0) {
                continue; // variants of a deleted integration cannot be offered or changed
            }
            $existing = $this->variants->findByEgg($gameId, $integrationId, $eggId);
            if ($existing === null && !$row['offered']) {
                continue;
            }
            if ($existing !== null && !$row['offered']) {
                if ((int) $existing['active'] === 1) {
                    $plan[] = ['key' => $key, 'id' => (int) $existing['id'], 'kind' => 'deactivated', 'data' => ['active' => 0, 'is_default' => 0]];
                }
                continue;
            }

            $data = [];
            if ($existing === null) {
                $integration = $this->panel($integrationId) ?? throw ValidationException::withMessages(['variants' => 'Choose an active Pterodactyl integration.']);
                $egg = null;
                foreach ($this->eggs($integration, $row['nest']) as $candidate) {
                    if ($candidate['id'] === $eggId) {
                        $egg = $candidate;
                    }
                }
                if ($egg === null) {
                    throw ValidationException::withMessages(['variants' => 'An egg of the list no longer exists in Pterodactyl. Load the list again.']);
                }
                $images = $egg['docker_images'];
                $data = [
                    'game_id' => $gameId, 'integration_id' => $integrationId, 'nest_id' => $egg['nest_id'], 'egg_id' => $eggId,
                    'egg_name' => $egg['name'], 'egg_description' => $egg['description'] !== '' ? $egg['description'] : null, 'egg_images' => $images,
                    'available' => 1, 'synced_at' => $now,
                ];
                $fallbackName = $egg['name'];
            } else {
                $images = GameVariantRepository::images($existing);
                $fallbackName = (string) ($existing['egg_name'] ?? $existing['name']);
            }
            $image = trim((string) $row['docker_image']);
            if ($image !== '' && !in_array($image, $images, true)) {
                throw ValidationException::withMessages(['variants' => 'Choose one of the Docker images of the egg.']);
            }
            $loader = (string) $row['mod_loader'];
            $name = trim((string) $row['name']);
            $description = trim((string) $row['description']);
            $data += [
                'name' => mb_substr($name !== '' ? $name : ($fallbackName !== '' ? $fallbackName : 'Egg ' . $eggId), 0, 100),
                'description' => $description !== '' ? mb_substr($description, 0, 300) : null,
                'sort' => (int) ($row['sort'] ?? 0),
                'min_memory_mb' => ($row['min_memory_gb'] ?? 0) > 0 ? (int) $row['min_memory_gb'] * 1024 : null,
                'docker_image' => $image !== '' ? $image : null,
                'mod_loader' => in_array($loader, GameVariantRepository::MOD_LOADERS, true) ? $loader : null,
                'active' => 1,
            ];
            $plan[] = ['key' => $key, 'id' => $existing !== null ? (int) $existing['id'] : null, 'kind' => $existing === null ? 'created' : 'updated', 'data' => $data];
        }

        // 2. Write everything at once (the caller audits after the commit).
        return $this->db->transaction(function () use ($plan, $gameId, $defaultKey): array {
            $counts = ['created' => 0, 'updated' => 0, 'deactivated' => 0];
            $defaultId = null;
            foreach ($plan as $step) {
                $id = $this->variants->save($step['id'], $step['data']);
                $counts[$step['kind']]++;
                if ($step['kind'] !== 'deactivated' && $defaultKey === $step['key']) {
                    $defaultId = $id;
                }
            }
            $this->variants->ensureDefault($gameId, $defaultId);

            return $counts;
        });
    }

    /**
     * Refreshes the Pterodactyl data of a game's variants (egg name,
     * description, images, nest). Display texts that staff did not change
     * follow the panel; an image that the egg no longer has falls back to
     * the egg default. Eggs that are gone are marked unavailable – never
     * deleted. A panel that cannot be read leaves its variants unchanged.
     *
     * @return array{updated: int, unavailable: int, failed: list<string>}
     */
    public function sync(int $gameId): array
    {
        $result = ['updated' => 0, 'unavailable' => 0, 'failed' => []];
        $byPanel = [];
        foreach ($this->variants->forGame($gameId) as $variant) {
            if ($variant['integration_id'] !== null) {
                $byPanel[(int) $variant['integration_id']][] = $variant;
            }
        }
        $now = $this->clock->nowString();
        foreach ($byPanel as $integrationId => $variants) {
            $integration = $this->integrationRepository->find($integrationId);
            if ($integration === null || $integration->type !== IntegrationType::PTERODACTYL) {
                $result['failed'][] = '#' . $integrationId;
                continue;
            }
            try {
                $eggs = [];
                $nests = $this->generation($integration) === 2 ? [null] : array_values(array_unique(array_filter(array_map(static fn (array $v): int => (int) $v['nest_id'], $variants))));
                foreach ($nests as $nest) {
                    foreach ($this->eggs($integration, $nest, '', true) as $egg) {
                        $eggs[$egg['id']] = $egg;
                    }
                }
            } catch (IntegrationException $exception) {
                $result['failed'][] = $integration->name;
                $this->logger->warning('Game variants could not be synchronised', ['integration' => $integrationId, 'message' => $exception->getMessage()]);
                continue;
            }
            foreach ($variants as $variant) {
                $egg = $eggs[(int) $variant['egg_id']] ?? null;
                if ($egg === null) {
                    if ((int) $variant['available'] === 1) {
                        $this->variants->save((int) $variant['id'], ['available' => 0, 'is_default' => 0, 'synced_at' => $now]);
                        $result['unavailable']++;
                    }
                    continue;
                }
                $data = [
                    'nest_id' => $egg['nest_id'], 'egg_name' => $egg['name'], 'egg_description' => $egg['description'] !== '' ? $egg['description'] : null,
                    'egg_images' => $egg['docker_images'], 'available' => 1, 'synced_at' => $now,
                ];
                if ((string) $variant['name'] === (string) ($variant['egg_name'] ?? '') && $egg['name'] !== '') {
                    $data['name'] = mb_substr($egg['name'], 0, 100);
                }
                if ((string) ($variant['description'] ?? '') === mb_substr((string) ($variant['egg_description'] ?? ''), 0, 300) && $variant['egg_description'] !== null) {
                    $data['description'] = $egg['description'] !== '' ? mb_substr($egg['description'], 0, 300) : null;
                }
                if ($variant['docker_image'] !== null && !in_array((string) $variant['docker_image'], $egg['docker_images'], true)) {
                    $data['docker_image'] = null;
                }
                $this->variants->save((int) $variant['id'], $data);
                $result['updated']++;
            }
        }
        $this->variants->ensureDefault($gameId);

        return $result;
    }
}
