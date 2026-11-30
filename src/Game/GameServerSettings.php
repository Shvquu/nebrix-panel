<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Integration\IntegrationException;

/**
 * Pterodactyl settings of a game server: the values of the product (copied
 * to the service when it was ordered) win, missing ones come from the game.
 *
 * - Egg: the product's egg (with its nest) when the product sets one,
 *   otherwise the game's egg and nest. Products without a game keep using
 *   their own egg as before.
 * - The game's Docker image and environment belong to the game's egg: they
 *   are used only when the server gets that egg (the product sets no egg or
 *   the same one). A product with its own, different egg gets only its own
 *   image and variables; everything else is the default of its egg.
 * - Docker image: the product's, else the game's (with the game's egg),
 *   else the egg's default.
 * - Environment: the game's values (with the game's egg), overridden key by
 *   key by the product's values; variables set by neither use the egg
 *   defaults.
 * - Server software (game variant, chosen by the customer): for products
 *   without their own egg the variant's egg and nest replace the game's.
 *   Docker image: product → variant → game (only when the variant uses the
 *   game's egg) → egg default; environment: egg defaults ← game values
 *   (only with the game's egg) ← product values. A product with its own egg
 *   ignores the variant (product-level egg wins).
 */
final class GameServerSettings
{
    /**
     * @param array<string, mixed> $config service (or product) configuration
     * @param array<string, mixed>|null $game row of nx_games
     * @param array<string, mixed>|null $variant row of nx_game_variants (the service's server software)
     * @return array{nest_id: int|null, egg_id: int, docker_image: string, environment: array<string, string>}
     *
     * @throws IntegrationException when neither the product nor the game names an egg
     */
    public static function resolve(array $config, ?array $game, ?array $variant = null): array
    {
        $ownEgg = (int) ($config['egg_id'] ?? 0);
        $gameEgg = $game !== null ? (int) ($game['egg_id'] ?? 0) : 0;
        $variantEgg = $variant !== null ? (int) ($variant['egg_id'] ?? 0) : 0;
        if ($ownEgg <= 0 && $variantEgg > 0) {
            $gameEggUsed = $game !== null && $gameEgg === $variantEgg;
            $image = trim((string) ($config['docker_image'] ?? ''));
            $image = $image !== '' ? $image : trim((string) ($variant['docker_image'] ?? ''));
            if ($image === '' && $gameEggUsed) {
                $image = trim((string) ($game['docker_image'] ?? ''));
            }

            return [
                'nest_id' => (int) ($variant['nest_id'] ?? 0) > 0 ? (int) $variant['nest_id'] : null,
                'egg_id' => $variantEgg,
                'docker_image' => $image,
                'environment' => array_merge($gameEggUsed ? self::environment($game['environment'] ?? null) : [], self::environment($config['environment'] ?? null)),
            ];
        }
        if ($ownEgg <= 0 && $gameEgg <= 0) {
            throw new IntegrationException('No Pterodactyl egg is configured: set the egg of the game or of the product.');
        }
        // Egg IDs are unique within a panel: a product naming the game's egg uses the game's egg.
        $gameEggUsed = $gameEgg > 0 && ($ownEgg <= 0 || $ownEgg === $gameEgg);
        $egg = $ownEgg > 0 ? $ownEgg : $gameEgg;
        // The product's egg comes with the product's nest (never the game's nest with another egg).
        $nest = $ownEgg > 0 ? (int) ($config['nest_id'] ?? 0) : 0;
        if ($nest <= 0 && $gameEggUsed && $game !== null) {
            $nest = (int) ($game['nest_id'] ?? 0);
        }
        $image = trim((string) ($config['docker_image'] ?? ''));
        $environment = self::environment($config['environment'] ?? null);
        if ($gameEggUsed && $game !== null) {
            $image = $image !== '' ? $image : trim((string) ($game['docker_image'] ?? ''));
            $environment = array_merge(self::environment($game['environment'] ?? null), $environment);
        }

        return [
            'nest_id' => $nest > 0 ? $nest : null,
            'egg_id' => $egg,
            'docker_image' => $image,
            'environment' => $environment,
        ];
    }

    /**
     * A JSON object of egg variables as name => value (anything else = none).
     *
     * @return array<string, string>
     */
    public static function environment(mixed $json): array
    {
        $decoded = is_string($json) && trim($json) !== '' ? json_decode($json, true) : (is_array($json) ? $json : null);
        if (!is_array($decoded)) {
            return [];
        }
        $environment = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $environment[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        return $environment;
    }

    /**
     * Product resources below the minimum of its game (config key => message).
     *
     * @param array<string, mixed> $game
     * @param array<string, mixed> $config product configuration
     * @return array<string, string>
     */
    public static function minimumErrors(array $game, array $config): array
    {
        $errors = [];
        $minMemory = (int) ($game['min_memory_mb'] ?? 0);
        if ($minMemory > 0 && (int) ($config['memory_mb'] ?? 0) < $minMemory) {
            $errors['memory_mb'] = 'The memory is below the minimum of the game.';
        }
        $minDisk = (int) ($game['min_disk_mb'] ?? 0);
        if ($minDisk > 0 && (int) ($config['disk_mb'] ?? 0) < $minDisk) {
            $errors['disk_mb'] = 'The disk is below the minimum of the game.';
        }
        // 0 % = no CPU limit, which always meets the minimum.
        $minCpu = (int) ($game['min_cpu_percent'] ?? 0);
        $cpu = (int) ($config['cpu_percent'] ?? 0);
        if ($minCpu > 0 && $cpu > 0 && $cpu < $minCpu) {
            $errors['cpu_percent'] = 'The CPU limit is below the minimum of the game.';
        }

        return $errors;
    }
}
