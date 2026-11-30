<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Games of the game server catalog (nx_games): name, address, texts, cover
 * image and the Pterodactyl mapping used when a server of the game is set
 * up. Game server products (category "minecraft") may belong to one game.
 */
class GameRepository
{
    /** Pattern of a game address (/products/gameserver/{slug}). */
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    private const WRITABLE = [
        'slug', 'name', 'short_description', 'description', 'image', 'sort_order', 'is_active', 'nest_id', 'egg_id',
        'docker_image', 'environment', 'min_memory_mb', 'min_disk_mb', 'min_cpu_percent', 'startup_notes',
        // Live area: status query of the "Play now" section.
        'query_protocol', 'query_port_offset', 'mods_enabled', 'mod_loader', 'mod_game_version',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * All games for the administration, with the number of products and
     * running services.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll(
            "SELECT g.*,
                (SELECT COUNT(*) FROM `nx_products` p WHERE p.`game_id` = g.`id` AND p.`archived_at` IS NULL) AS product_count,
                (SELECT COUNT(*) FROM `nx_services` s WHERE s.`game_id` = g.`id` AND s.`status` IN ('pending', 'provisioning', 'active', 'suspended', 'failed')) AS service_count
             FROM `nx_games` g ORDER BY g.`sort_order`, g.`name` LIMIT 500",
        );
    }

    /**
     * Active games in display order.
     *
     * @return list<array<string, mixed>>
     */
    public function active(): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_games` WHERE `is_active` = 1 ORDER BY `sort_order`, `name` LIMIT 500');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_games` WHERE `id` = ?', [$id]);
    }

    /**
     * An active game by its address (website, store), or null.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveBySlug(string $slug): ?array
    {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || strlen($slug) > 60) {
            return null;
        }

        return $this->db->fetchOne('SELECT * FROM `nx_games` WHERE `slug` = ? AND `is_active` = 1', [$slug]);
    }

    /**
     * Games for the product form: id => name (inactive ones marked by the caller).
     *
     * @return array<int, array{name: string, active: bool}>
     */
    public function options(): array
    {
        $options = [];
        foreach ($this->db->fetchAll('SELECT `id`, `name`, `is_active` FROM `nx_games` ORDER BY `sort_order`, `name` LIMIT 500') as $row) {
            $options[(int) $row['id']] = ['name' => (string) $row['name'], 'active' => (int) $row['is_active'] === 1];
        }

        return $options;
    }

    public function slugExists(string $slug, int $exceptId = 0): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_games` WHERE `slug` = ? AND `id` <> ?', [$slug, $exceptId]) > 0;
    }

    /**
     * Creates (id null) or updates a game.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extra columns set by the controller (e.g. the image)
     */
    public function save(?int $id, array $data, array $extra = []): int
    {
        $row = array_intersect_key($data + $extra, array_flip(self::WRITABLE));
        $now = $this->clock->nowString();
        if ($id === null) {
            return $this->db->insert('nx_games', $row + ['created_at' => $now, 'updated_at' => $now]);
        }
        $this->db->update('nx_games', $row + ['updated_at' => $now], ['id' => $id]);

        return $id;
    }

    /**
     * Products and services that refer to the game (it cannot be deleted
     * while there are any; deactivate it instead).
     *
     * @return array{products: int, services: int}
     */
    public function usage(int $id): array
    {
        return [
            'products' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_products` WHERE `game_id` = ?', [$id]),
            'services' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_services` WHERE `game_id` = ?', [$id]),
        ];
    }

    public function delete(int $id): void
    {
        $this->db->delete('nx_games', ['id' => $id]);
    }

    /** Whether an image is the cover of an active game (public). */
    public function isPublicImage(string $name): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_games` WHERE `image` = ? AND `is_active` = 1', [$name]) > 0;
    }

    /** Whether an image belongs to any game (staff preview of inactive games). */
    public function isImage(string $name): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_games` WHERE `image` = ?', [$name]) > 0;
    }

    /** Newest change of the active games (sitemap). */
    public function lastChange(): ?string
    {
        $value = $this->db->fetchValue('SELECT MAX(`updated_at`) FROM `nx_games` WHERE `is_active` = 1');

        return is_string($value) ? $value : null;
    }

    /**
     * Products of a game below its minimum resources (shown as a warning
     * after the minimum was raised).
     *
     * @param array<string, mixed> $game
     * @return list<string> product names
     */
    public function productsBelowMinimum(array $game): array
    {
        $names = [];
        foreach ($this->db->fetchAll('SELECT `name`, `provisioning_config` FROM `nx_products` WHERE `game_id` = ? AND `is_active` = 1 ORDER BY `name`', [(int) $game['id']]) as $row) {
            $config = json_decode((string) $row['provisioning_config'], true);
            if (is_array($config) && GameServerSettings::minimumErrors($game, $config) !== []) {
                $names[] = (string) $row['name'];
            }
        }

        return $names;
    }
}
