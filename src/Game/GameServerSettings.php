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
 * - Docker image: the product's, else the game's, else the egg's default.
 * - Environment: the game's default values, overridden key by key by the
 *   product's values; variables set by neither use the egg defaults.
 */
final class GameServerSettings
{
    /**
     * @param array<string, mixed> $config service (or product) configuration
     * @param array<string, mixed>|null $game row of nx_games
     * @return array{nest_id: int|null, egg_id: int, docker_image: string, environment: array<string, string>}
     *
     * @throws IntegrationException when neither the product nor the game names an egg
     */
    public static function resolve(array $config, ?array $game): array
    {
        $ownEgg = (int) ($config['egg_id'] ?? 0);
        if ($ownEgg > 0) {
            $nest = (int) ($config['nest_id'] ?? 0);
            $egg = $ownEgg;
        } elseif ($game !== null && (int) ($game['egg_id'] ?? 0) > 0) {
            $nest = (int) ($game['nest_id'] ?? 0);
            $egg = (int) $game['egg_id'];
        } else {
            throw new IntegrationException('No Pterodactyl egg is configured: set the egg of the game or of the product.');
        }
        $image = trim((string) ($config['docker_image'] ?? ''));
        if ($image === '' && $game !== null) {
            $image = trim((string) ($game['docker_image'] ?? ''));
        }

        return [
            'nest_id' => $nest > 0 ? $nest : null,
            'egg_id' => $egg,
            'docker_image' => $image,
            'environment' => array_merge(self::environment($game['environment'] ?? null), self::environment($config['environment'] ?? null)),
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
