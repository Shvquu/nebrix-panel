<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductConfigurator;

/**
 * Which server software (game variants) a product offers – the same rules
 * for the website, the store, the cart and the order:
 *
 * - only game server products of a game; a product that sets its own egg
 *   keeps that egg and offers no choice (product-level egg wins);
 * - only active variants whose egg still exists, of the product's
 *   Pterodactyl integration (egg IDs belong to one panel);
 * - a variant with a minimum memory is offered only where the server gets
 *   at least that much: packages below it do not offer it, the
 *   configurator raises its lower bound for it.
 */
final class VariantOffer
{
    /**
     * Variants of the product's game that the product can use (memory not yet considered).
     *
     * @param array<string, mixed> $product
     * @param list<array<string, mixed>> $gameVariants active variants of the product's game
     * @return list<array<string, mixed>>
     */
    public static function forProduct(array $product, array $gameVariants): array
    {
        if (($product['category'] ?? null) !== ProductCategory::MINECRAFT || ($product['game_id'] ?? null) === null) {
            return [];
        }
        $config = is_array($product['provisioning_config'] ?? null) ? $product['provisioning_config'] : [];
        if ((int) ($config['egg_id'] ?? 0) > 0) {
            return [];
        }
        $integration = ($product['integration_id'] ?? null) !== null ? (int) $product['integration_id'] : null;

        return array_values(array_filter($gameVariants, static fn (array $variant): bool => (int) $variant['game_id'] === (int) $product['game_id']
            && (int) $variant['active'] === 1 && (int) $variant['available'] === 1
            && ($integration === null || (int) ($variant['integration_id'] ?? 0) === $integration)));
    }

    /**
     * Variants a server with this much memory can run.
     *
     * @param list<array<string, mixed>> $variants
     * @return list<array<string, mixed>>
     */
    public static function withMemory(array $variants, int $memoryMb): array
    {
        return array_values(array_filter($variants, static fn (array $variant): bool => (int) ($variant['min_memory_mb'] ?? 0) <= $memoryMb));
    }

    /**
     * Variants a package offers: for a configurator every variant (its
     * memory slider starts at the variant's minimum), for a fixed package
     * only those its memory allows.
     *
     * @param array<string, mixed> $product
     * @param list<array<string, mixed>> $variants result of forProduct()
     * @return list<array<string, mixed>>
     */
    public static function forPackage(array $product, array $variants): array
    {
        if (ProductConfigurator::enabled($product)) {
            $ranges = ProductConfigurator::ranges($product) ?? [];
            $max = (int) ($ranges['memory_gb']['max'] ?? 0) * 1024;

            return $max > 0 ? self::withMemory($variants, $max) : $variants;
        }
        $config = is_array($product['provisioning_config'] ?? null) ? $product['provisioning_config'] : [];

        return self::withMemory($variants, (int) ($config['memory_mb'] ?? 0));
    }

    /**
     * The default among variants: the flagged one, else the first.
     *
     * @param list<array<string, mixed>> $variants
     * @return array<string, mixed>|null
     */
    public static function default(array $variants): ?array
    {
        return GameVariantRepository::defaultOf($variants);
    }

    /**
     * Memory (MB) a configurator choice or a package gives the server.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed>|null $configuration configurator choice (memory_gb) or null for a package
     */
    public static function memoryOf(array $product, ?array $configuration): int
    {
        if ($configuration !== null && isset($configuration['memory_gb'])) {
            return (int) $configuration['memory_gb'] * 1024;
        }
        $config = is_array($product['provisioning_config'] ?? null) ? $product['provisioning_config'] : [];

        return (int) ($config['memory_mb'] ?? 0);
    }

    /**
     * Lowest memory (GB) of the configurator slider for a variant: the
     * product's included memory or the variant's minimum, rounded up to
     * whole GB.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function minimumGb(?array $variant, int $includedGb): int
    {
        $minimum = $variant !== null ? (int) ceil((int) ($variant['min_memory_mb'] ?? 0) / 1024) : 0;

        return max($includedGb, $minimum);
    }
}
