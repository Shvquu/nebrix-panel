<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Server software of the games (nx_game_variants): the Pterodactyl eggs a
 * game offers, e.g. Vanilla, Paper and Forge for Minecraft. A variant is
 * offered to customers while it is active and its egg still exists in
 * Pterodactyl (available). Variants are never deleted by a sync.
 */
class GameVariantRepository
{
    /** Loaders of the mod installer a variant can name (Modrinth loader names). */
    public const MOD_LOADERS = ['paper', 'purpur', 'spigot', 'bukkit', 'folia', 'fabric', 'forge', 'neoforge', 'quilt', 'velocity', 'bungeecord', 'waterfall'];

    private const WRITABLE = [
        'game_id', 'integration_id', 'nest_id', 'egg_id', 'name', 'description', 'docker_image', 'mod_loader', 'min_memory_mb', 'sort',
        'is_default', 'active', 'available', 'egg_name', 'egg_description', 'egg_images', 'synced_at',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Every variant of a game (administration), default and active ones first.
     *
     * @return list<array<string, mixed>>
     */
    public function forGame(int $gameId): array
    {
        return array_map(self::decode(...), $this->db->fetchAll(
            'SELECT v.*, i.`name` AS integration_name FROM `nx_game_variants` v LEFT JOIN `nx_integrations` i ON i.`id` = v.`integration_id`
             WHERE v.`game_id` = ? ORDER BY v.`active` DESC, v.`sort`, v.`name`, v.`id` LIMIT 200',
            [$gameId],
        ));
    }

    /**
     * Variants customers can choose (active, egg available) of a game, in
     * display order; with an integration only the eggs of that panel.
     *
     * @return list<array<string, mixed>>
     */
    public function active(int $gameId, ?int $integrationId = null): array
    {
        $sql = 'SELECT * FROM `nx_game_variants` WHERE `game_id` = ? AND `active` = 1 AND `available` = 1';
        $params = [$gameId];
        if ($integrationId !== null) {
            $sql .= ' AND `integration_id` = ?';
            $params[] = $integrationId;
        }

        return array_map(self::decode(...), $this->db->fetchAll($sql . ' ORDER BY `sort`, `name`, `id` LIMIT 100', $params));
    }

    /**
     * Active variants of all games (website catalog): game ID => variants.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    public function activeByGame(): array
    {
        $byGame = [];
        foreach ($this->db->fetchAll('SELECT * FROM `nx_game_variants` WHERE `active` = 1 AND `available` = 1 ORDER BY `game_id`, `sort`, `name`, `id` LIMIT 2000') as $row) {
            $byGame[(int) $row['game_id']][] = self::decode($row);
        }

        return $byGame;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM `nx_game_variants` WHERE `id` = ?', [$id]);

        return $row !== null ? self::decode($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByEgg(int $gameId, int $integrationId, int $eggId): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM `nx_game_variants` WHERE `game_id` = ? AND `integration_id` = ? AND `egg_id` = ?', [$gameId, $integrationId, $eggId]);

        return $row !== null ? self::decode($row) : null;
    }

    /**
     * Creates (id null) or updates a variant.
     *
     * @param array<string, mixed> $data
     */
    public function save(?int $id, array $data): int
    {
        $row = array_intersect_key($data, array_flip(self::WRITABLE));
        if (array_key_exists('egg_images', $row) && is_array($row['egg_images'])) {
            $row['egg_images'] = json_encode($row['egg_images'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $now = $this->clock->nowString();
        if ($id === null) {
            return $this->db->insert('nx_game_variants', $row + ['created_at' => $now, 'updated_at' => $now]);
        }
        $this->db->update('nx_game_variants', $row + ['updated_at' => $now], ['id' => $id]);

        return $id;
    }

    /**
     * Makes one variant the default of its game (the others lose the flag);
     * without a usable choice the first active variant becomes the default.
     */
    public function ensureDefault(int $gameId, ?int $variantId = null): void
    {
        $active = $this->db->fetchAll('SELECT `id` FROM `nx_game_variants` WHERE `game_id` = ? AND `active` = 1 AND `available` = 1 ORDER BY `sort`, `name`, `id`', [$gameId]);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $active);
        if ($variantId === null || !in_array($variantId, $ids, true)) {
            $current = $this->db->fetchValue('SELECT `id` FROM `nx_game_variants` WHERE `game_id` = ? AND `is_default` = 1 AND `active` = 1 AND `available` = 1 LIMIT 1', [$gameId]);
            $variantId = $current !== null ? (int) $current : ($ids[0] ?? null);
        }
        $this->db->run('UPDATE `nx_game_variants` SET `is_default` = IF(`id` = ?, 1, 0) WHERE `game_id` = ?', [$variantId ?? 0, $gameId]);
    }

    /**
     * The default variant of a list (flag, else the first one).
     *
     * @param list<array<string, mixed>> $variants
     * @return array<string, mixed>|null
     */
    public static function defaultOf(array $variants): ?array
    {
        foreach ($variants as $variant) {
            if ((int) $variant['is_default'] === 1) {
                return $variant;
            }
        }

        return $variants[0] ?? null;
    }

    /**
     * Docker images of the egg as stored at the last sync: label => image.
     *
     * @param array<string, mixed> $variant
     * @return array<string, string>
     */
    public static function images(array $variant): array
    {
        $images = $variant['egg_images'] ?? [];

        return is_array($images) ? array_filter($images, 'is_string') : [];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $images = is_string($row['egg_images'] ?? null) ? json_decode($row['egg_images'], true) : null;
        $row['egg_images'] = is_array($images) ? array_filter($images, 'is_string') : [];

        return $row;
    }
}
