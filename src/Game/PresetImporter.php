<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Audit\AuditLogger;
use Nebrix\Billing\Money;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductConfigurator;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Integration\Integration;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Repository\ProductRepository;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Imports the game catalog preset (resources/games/preset.php): games with
 * German texts, placeholder covers, status query and mod settings, their
 * server software (Pterodactyl eggs matched by name) and products with
 * prices. Always previewed first (Admin → Games → "Import preset" or
 * `bin/nebrix games:import-preset --dry-run`).
 *
 * - Eggs are loaded from the chosen Pterodactyl integration (1.x: every
 *   nest) and matched by normalised name/aliases. Matched games are created
 *   active with their eggs as server software variants; games without a
 *   matching egg are created INACTIVE with inactive products and the hint
 *   "assign an egg".
 * - Nothing existing is overwritten: games and products are matched by
 *   their address (slug); existing ones are skipped and reported, so a
 *   second run changes nothing.
 * - Prices in the preset are gross; products store net prices (gross /
 *   (1 + VAT), rounded to the cent). Where a ",99" price cannot be shown
 *   with whole-cent net prices, the next lower gross price is used and
 *   marked ("exact" = false).
 */
class PresetImporter
{
    public const FILE = '/resources/games/preset.php';

    /** Words ignored when egg names are compared. */
    private const NOISE = ['server', 'dedicated', 'egg'];

    public function __construct(
        private readonly Config $config,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly GameRepository $games,
        private readonly GameVariantRepository $variants,
        private readonly GameVariantService $eggs,
        private readonly ProductRepository $products,
        private readonly GameImageStore $images,
        private readonly IntegrationManager $integrations,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The preset data file.
     *
     * @return array<string, mixed>
     */
    public function preset(): array
    {
        $file = $this->config->string('paths.base') . self::FILE;
        $preset = is_file($file) ? require $file : null;
        if (!is_array($preset) || !is_array($preset['games'] ?? null)) {
            throw new PresetImportException('The game catalog preset is missing or invalid.');
        }

        return $preset;
    }

    /**
     * Normalised name for matching: lowercase, apostrophes removed, other
     * characters become spaces, the words "server", "dedicated" and "egg"
     * are ignored ("Garry's Mod" = "garrys mod", "ARK: Survival Evolved" =
     * "ark survival evolved").
     */
    public static function normalise(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = str_replace(["'", '’', '`', '´'], '', $name);
        $name = (string) preg_replace('/[^a-z0-9]+/', ' ', $name);
        $words = array_filter(explode(' ', $name), static fn (string $word): bool => $word !== '' && !in_array($word, self::NOISE, true));

        return implode(' ', $words);
    }

    /**
     * Net price (cents) for a gross price and whether the website shows
     * exactly that gross price (net + VAT rounded half up, Money::tax()).
     * Unreachable prices use the highest gross price below them.
     *
     * @return array{net: int, gross: int, exact: bool}
     */
    public static function netPrice(int $gross, int $rateBp): array
    {
        $net = intdiv($gross * 10000 + intdiv(10000 + $rateBp, 2), 10000 + $rateBp);
        for ($candidate = $net + 1; $candidate >= max(0, $net - 2); $candidate--) {
            $shown = $candidate + Money::tax($candidate, $rateBp);
            if ($shown === $gross) {
                return ['net' => $candidate, 'gross' => $shown, 'exact' => true];
            }
            if ($shown < $gross) {
                return ['net' => $candidate, 'gross' => $shown, 'exact' => false];
            }
        }

        return ['net' => $net, 'gross' => $net + Money::tax($net, $rateBp), 'exact' => false];
    }

    /**
     * What an import would do.
     *
     * @return array{games: list<array<string, mixed>>, counts: array<string, int>, generation: int, location: int, location_name: string}
     *
     * @throws IntegrationException
     * @throws PresetImportException when the location cannot be determined
     */
    public function preview(Integration $integration, ?int $locationId): array
    {
        $preset = $this->preset();
        $generation = $this->eggs->generation($integration);
        [$location, $locationName] = $this->location($integration, $locationId);
        $panelEggs = $this->panelEggs($integration, $generation);
        $existingGames = array_flip(array_map('strval', array_column($this->db->fetchAll('SELECT `slug` FROM `nx_games`'), 'slug')));
        $existingProducts = array_flip(array_map('strval', array_column($this->db->fetchAll('SELECT `slug` FROM `nx_products`'), 'slug')));
        $rate = (int) ($preset['tax_rate_bp'] ?? 1900);
        $counts = ['games' => 0, 'games_skipped' => 0, 'unmatched' => 0, 'variants' => 0, 'products' => 0, 'products_skipped' => 0, 'inexact' => 0];

        $games = [];
        foreach ($preset['games'] as $sort => $definition) {
            $slug = (string) $definition['slug'];
            $exists = isset($existingGames[$slug]);
            $matched = [];
            $missing = [];
            foreach ($definition['eggs'] ?? [] as $eggDefinition) {
                $egg = self::match($panelEggs, $eggDefinition['aliases'] ?? []);
                if ($egg === null) {
                    $missing[] = (string) $eggDefinition['name'];
                    continue;
                }
                $matched[] = ['definition' => $eggDefinition, 'egg' => $egg];
            }
            $active = $matched !== [];
            $products = [];
            foreach ($this->productDefinitions($definition, $preset) as $product) {
                $price = self::netPrice($product['gross_target'], $rate);
                $skip = $exists || isset($existingProducts[$product['slug']]);
                $products[] = $product + $price + ['action' => $skip ? 'skip' : 'create', 'active' => $active];
                if (!$skip) {
                    $counts['products']++;
                    $counts['inexact'] += $price['exact'] ? 0 : 1;
                } else {
                    $counts['products_skipped']++;
                }
            }
            if ($exists) {
                $counts['games_skipped']++;
            } else {
                $counts['games']++;
                $counts['unmatched'] += $active ? 0 : 1;
                $counts['variants'] += count($matched);
            }
            $games[] = [
                'slug' => $slug,
                'name' => (string) $definition['name'],
                'sort' => $sort,
                'action' => $exists ? 'skip' : 'create',
                'active' => $active,
                'matched' => array_map(static fn (array $m): array => [
                    'variant' => (string) $m['definition']['name'], 'egg' => $m['egg']['name'], 'egg_id' => $m['egg']['id'], 'nest_id' => $m['egg']['nest_id'],
                    'loader' => $m['definition']['loader'] ?? null, 'default' => (bool) ($m['definition']['default'] ?? false),
                ], $matched),
                'missing' => $missing,
                'query' => $definition['query']['protocol'] ?? null,
                'products' => $products,
                'definition' => $definition,
                'eggs' => $matched,
            ];
        }

        return ['games' => $games, 'counts' => $counts, 'generation' => $generation, 'location' => $location, 'location_name' => $locationName];
    }

    /**
     * Imports what the preview shows (the egg listing comes from the panel
     * or its short cache, existing games and products are checked again).
     *
     * @return array{games: list<array<string, mixed>>, counts: array<string, int>, generation: int, location: int, location_name: string, created: array{games: int, variants: int, products: int}}
     *
     * @throws IntegrationException
     * @throws PresetImportException also when the run stops midway (what was created is kept and audited)
     */
    public function apply(Integration $integration, ?int $locationId, ?int $actorId, ?string $ip): array
    {
        $preview = $this->preview($integration, $locationId);
        $preset = $this->preset();
        $now = $this->clock->nowString();
        // What was really committed (one transaction per game) – audited also when the run stops.
        $created = ['games' => 0, 'variants' => 0, 'products' => 0];
        $failure = null;
        try {
            foreach ($preview['games'] as $index => $game) {
                if ($game['action'] !== 'create') {
                    continue;
                }
                $definition = $game['definition'];
                $image = $this->cover((string) $game['slug']);
                try {
                    $preview['games'][$index]['id'] = $this->db->transaction(fn (): int => $this->createGame($integration, $preview['location'], $game, $definition, $preset, $image, $now));
                } catch (\Throwable $exception) {
                    $this->images->delete($image);
                    throw $exception;
                }
                $created['games']++;
                $created['variants'] += count($game['eggs']);
                $created['products'] += count(array_filter($game['products'], static fn (array $product): bool => $product['action'] === 'create'));
            }
        } catch (\Throwable $exception) {
            $failure = $exception;
            $this->logger->error('Game preset import stopped', ['integration' => $integration->id, 'created' => $created, 'exception' => $exception::class, 'message' => $exception->getMessage()]);

            throw new PresetImportException('The import stopped because of an error. The games created until then are kept; run the import again to add the rest. Details are in the log.', 0, $exception);
        } finally {
            $this->audit->log($actorId, 'game.preset_imported', 'integration', $integration->id, [
                'planned' => $preview['counts'], 'created' => $created, 'complete' => $failure === null, 'location' => $preview['location'],
            ], $ip);
        }
        $preview['created'] = $created;

        return $preview;
    }

    /**
     * @param array<string, mixed> $game preview entry
     * @param array<string, mixed> $definition preset entry
     * @param array<string, mixed> $preset
     */
    private function createGame(Integration $integration, int $location, array $game, array $definition, array $preset, ?string $image, string $now): int
    {
        $packages = $definition['packages'];
        [$smallestGb, , $smallestCores, $smallestDisk] = $packages[0];
        $default = null;
        foreach ($game['eggs'] as $matched) {
            if (($matched['definition']['default'] ?? false) === true) {
                $default = $matched;
                break;
            }
        }
        $default ??= $game['eggs'][0] ?? null;
        $mods = is_array($definition['mods'] ?? null) ? $definition['mods'] : null;
        $gameId = $this->games->save(null, [
            'slug' => (string) $definition['slug'],
            'name' => (string) $definition['name'],
            'short_description' => (string) $definition['short_description'],
            'description' => (string) $definition['description'],
            'sort_order' => (int) $game['sort'] * 10,
            'is_active' => $game['active'] ? 1 : 0,
            'nest_id' => $default !== null ? $default['egg']['nest_id'] : null,
            'egg_id' => $default !== null ? $default['egg']['id'] : null,
            'min_memory_mb' => (int) $smallestGb * 1024,
            'min_disk_mb' => (int) $smallestDisk * 1024,
            'min_cpu_percent' => (int) $smallestCores * 100,
            'startup_notes' => (string) ($preset['startup_notes'] ?? ''),
            'query_protocol' => $definition['query']['protocol'] ?? null,
            'query_port_offset' => (int) ($definition['query']['offset'] ?? 0),
            'mods_enabled' => $mods !== null && ($mods['enabled'] ?? false) === true ? 1 : 0,
            'mod_loader' => $mods['loader'] ?? null,
        ], $image !== null ? ['image' => $image] : []);

        foreach ($game['eggs'] as $sort => $matched) {
            $eggDefinition = $matched['definition'];
            $egg = $matched['egg'];
            $this->variants->save(null, [
                'game_id' => $gameId, 'integration_id' => $integration->id, 'nest_id' => $egg['nest_id'], 'egg_id' => $egg['id'],
                'name' => mb_substr((string) $eggDefinition['name'], 0, 100),
                'description' => isset($eggDefinition['description']) ? mb_substr((string) $eggDefinition['description'], 0, 300) : null,
                'docker_image' => null,
                'mod_loader' => in_array($eggDefinition['loader'] ?? null, GameVariantRepository::MOD_LOADERS, true) ? $eggDefinition['loader'] : null,
                'min_memory_mb' => isset($eggDefinition['min_memory_gb']) ? (int) $eggDefinition['min_memory_gb'] * 1024 : null,
                'sort' => $sort * 10, 'is_default' => $matched === $default ? 1 : 0, 'active' => 1, 'available' => 1,
                'egg_name' => $egg['name'], 'egg_description' => $egg['description'] !== '' ? $egg['description'] : null, 'egg_images' => $egg['docker_images'], 'synced_at' => $now,
            ]);
        }

        $cycles = is_array($preset['billing_cycles'] ?? null) ? $preset['billing_cycles'] : [];
        foreach ($game['products'] as $sort => $product) {
            if ($product['action'] !== 'create') {
                continue;
            }
            $this->products->create([
                'category' => ProductCategory::MINECRAFT,
                'name' => $product['name'],
                'slug' => $product['slug'],
                'description' => '',
                'features' => (string) ($preset['features'] ?? '') . (string) ($definition['features_extra'] ?? ''),
                'price' => $product['net'],
                'setup_fee' => 0,
                'currency' => (string) ($preset['currency'] ?? 'EUR'),
                'billing_cycle' => 'monthly',
                'billing_cycles' => $cycles,
                'tax_rate_bp' => (int) ($preset['tax_rate_bp'] ?? 1900),
                'stock' => null,
                'is_visible' => 1,
                'is_active' => $game['active'] ? 1 : 0,
                'auto_provision' => 1,
                'integration_id' => $integration->id,
                'game_id' => $gameId,
                'website_line' => $product['kind'] === 'configurator' ? 'Konfigurator' : 'Pakete',
                'upgrade_group' => (string) $definition['slug'],
                'sort_order' => ($product['kind'] === 'configurator' ? 100 : 10) + $sort,
                'provisioning_config' => $product['config'] + ['location_id' => $location],
            ]);
        }

        return $gameId;
    }

    /**
     * Packages and the configurator of a game with their resources and gross prices.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $preset
     * @return list<array{kind: string, name: string, slug: string, memory_gb: int, gross_target: int, config: array<string, mixed>}>
     */
    private function productDefinitions(array $definition, array $preset): array
    {
        $products = [];
        $label = (string) ($definition['product_name'] ?? $definition['name']);
        $resources = static fn (int $gb, int $cores, int $disk, int $backups, int $databases, int $ports): array => [
            'memory_mb' => $gb * 1024, 'swap_mb' => 0, 'disk_mb' => $disk * 1024, 'cpu_percent' => $cores * 100, 'io' => 500,
            'databases' => $databases, 'allocations' => $ports, 'backups' => $backups,
        ];
        foreach ($definition['packages'] as [$gb, $gross, $cores, $disk, $backups, $databases, $ports]) {
            $products[] = [
                'kind' => 'package', 'name' => sprintf('%s %d GB', $label, $gb), 'slug' => sprintf('%s-%dgb', $definition['slug'], $gb), 'memory_gb' => (int) $gb,
                'gross_target' => (int) $gross, 'config' => $resources((int) $gb, (int) $cores, (int) $disk, (int) $backups, (int) $databases, (int) $ports),
            ];
        }
        $configurator = $definition['configurator'] ?? null;
        if (is_array($configurator)) {
            $units = is_array($preset['configurator'] ?? null) ? $preset['configurator'] : [];
            $rate = (int) ($preset['tax_rate_bp'] ?? 1900);
            [$gb, $gross, $cores, $disk, $backups, $databases, $ports] = $definition['packages'][0];
            $unit = static fn (int $grossCents): string => number_format(self::netPrice($grossCents, $rate)['net'] / 100, 2, '.', '');
            $products[] = [
                'kind' => 'configurator', 'name' => $label . ' Konfigurator', 'slug' => $definition['slug'] . '-konfigurator', 'memory_gb' => (int) $gb,
                'gross_target' => (int) $gross + (int) ($units['base_extra'] ?? 100),
                'config' => $resources((int) $gb, (int) $cores, (int) $disk, (int) $backups, (int) $databases, (int) $ports) + [
                    'configurator' => true,
                    'cfg_max_memory_gb' => (int) $configurator['max_memory_gb'], 'cfg_price_memory_gb' => $unit((int) $configurator['memory_gb']),
                    'cfg_max_cpu_cores' => (int) $configurator['max_cores'], 'cfg_price_cpu_core' => $unit((int) ($units['core'] ?? 100)),
                    'cfg_max_disk_gb' => (int) $configurator['max_disk_gb'], 'cfg_disk_step_gb' => (int) ($units['disk_step_gb'] ?? 10), 'cfg_price_disk_step' => $unit((int) ($units['disk_step'] ?? 30)),
                    'cfg_max_backups' => (int) $configurator['max_backups'], 'cfg_price_backup' => $unit((int) ($units['backup'] ?? 30)),
                    'cfg_max_databases' => (int) $configurator['max_databases'], 'cfg_price_database' => $unit((int) ($units['database'] ?? 20)),
                    'cfg_max_ports' => (int) $configurator['max_ports'], 'cfg_price_port' => $unit((int) ($units['port'] ?? 40)),
                ],
            ];
        }

        foreach ($products as $product) {
            if ($product['kind'] === 'configurator' && ProductConfigurator::configErrors($product['config'], (string) ($preset['currency'] ?? 'EUR'), ProductCategory::MINECRAFT) !== []) {
                throw new PresetImportException(sprintf('The configurator of "%s" in the preset is inconsistent.', $definition['slug']));
            }
        }

        return $products;
    }

    /**
     * The first egg whose normalised name equals one of the aliases (in alias order).
     *
     * @param list<array<string, mixed>> $eggs
     * @param list<string> $aliases
     * @return array<string, mixed>|null
     */
    private static function match(array $eggs, array $aliases): ?array
    {
        $names = [];
        foreach ($eggs as $egg) {
            $names[self::normalise((string) $egg['name'])] ??= $egg;
        }
        foreach ($aliases as $alias) {
            $key = self::normalise((string) $alias);
            if ($key !== '' && isset($names[$key])) {
                return $names[$key];
            }
        }

        return null;
    }

    /**
     * Every egg of the panel (1.x: of every nest).
     *
     * @return list<array<string, mixed>>
     *
     * @throws IntegrationException
     */
    private function panelEggs(Integration $integration, int $generation): array
    {
        if ($generation === 2) {
            return $this->eggs->eggs($integration, null);
        }
        $eggs = [];
        foreach (array_keys($this->eggs->nests($integration)) as $nest) {
            array_push($eggs, ...$this->eggs->eggs($integration, $nest));
        }

        return $eggs;
    }

    /**
     * The Pterodactyl location of the products: the given one (must exist
     * in the panel) or the panel's only location.
     *
     * @return array{0: int, 1: string}
     *
     * @throws IntegrationException
     * @throws PresetImportException
     */
    private function location(Integration $integration, ?int $locationId): array
    {
        $locations = [];
        foreach ($this->integrations->pterodactyl($integration)->locations() as $location) {
            if ((int) ($location['id'] ?? 0) > 0) {
                $locations[(int) $location['id']] = trim((string) ($location['short'] ?? '') . ' ' . (string) ($location['long'] ?? ''));
            }
        }
        if ($locationId !== null) {
            if (!isset($locations[$locationId])) {
                throw new PresetImportException('The Pterodactyl location does not exist in this panel.');
            }

            return [$locationId, $locations[$locationId]];
        }
        if (count($locations) !== 1) {
            throw new PresetImportException('Choose the Pterodactyl location of the products (the panel has several or none).');
        }

        return [(int) array_key_first($locations), (string) reset($locations)];
    }

    /** Stores the placeholder cover of a game (null when the file is missing or invalid). */
    private function cover(string $slug): ?string
    {
        $source = $this->config->string('paths.base') . '/resources/games/covers/' . $slug . '.png';
        if (!is_file($source)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cover');
        if ($tmp === false || !copy($source, $tmp)) {
            return null;
        }
        try {
            return $this->images->localFiles()->store(['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'name' => $slug . '.png', 'size' => (int) filesize($tmp)]);
        } catch (RuntimeException $exception) {
            $this->logger->warning('Preset cover could not be stored', ['game' => $slug, 'message' => $exception->getMessage()]);
            if (is_file($tmp)) {
                unlink($tmp);
            }

            return null;
        }
    }
}
