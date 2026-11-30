<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use GuzzleHttp\ClientInterface;
use Nebrix\Auth\Role;
use Nebrix\Billing\Money;
use Nebrix\Catalog\ProductConfigurator;
use Nebrix\Console\Command\GamesImportPresetCommand;
use Nebrix\Console\Input;
use Nebrix\Console\Output;
use Nebrix\Core\Config;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameVariantRepository;
use Nebrix\Game\PresetImporter;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakePterodactyl;
use Nebrix\Tests\Support\MarketingTestHelpers;
use Nebrix\Tests\Support\TemporaryFiles;

/**
 * Game catalog preset (fake Pterodactyl panels, tested against a mock
 * only): egg matching by name and alias, inactive games without an egg,
 * server software variants with their mod loader, products with net
 * prices whose gross price ends on ,99 (where 19 % VAT allows it),
 * configurators that cost more than the same package, covers, no
 * overwrite, idempotent second run, CLI dry run, permissions.
 */
final class GamePresetTest extends FeatureTestCase
{
    use MarketingTestHelpers;

    private FakeHttp $http;

    private FakePterodactyl $panel;

    private int $integration;

    private string $imageDir = '';

    /** Gross targets of the preset that 19 % VAT cannot show with whole-cent net prices. */
    private const UNREACHABLE = [799, 899, 999, 1199];

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/nebrix-preset-' . bin2hex(random_bytes(4));
        $dir = $this->imageDir;
        $this->app->container()->set(GameImageStore::class, static fn ($c): GameImageStore => new GameImageStore($c->get(Config::class), $dir, false));
    }

    protected function tearDown(): void
    {
        TemporaryFiles::remove($this->imageDir);
        parent::tearDown();
    }

    private function setUpPanel(int $version = 2): void
    {
        $this->http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->panel = (new FakePterodactyl($this->http, $version))
            ->egg(1, 'Vanilla Minecraft', [], [], 1)
            ->egg(2, 'Paper', [], [], 1)
            ->egg(3, 'Forge Minecraft', [], [], 1)
            ->egg(4, 'Fabric', [], [], 1)
            ->egg(5, 'Bungeecord', [], [], 1)
            ->egg(6, 'Velocity', [], [], 1)
            ->egg(7, 'NeoForge', [], [], 1)
            ->egg(8, 'Sponge (SpongeVanilla)', [], [], 1)
            ->egg(9, 'Purpur', [], [], 1)
            ->egg(12, 'Rust', ['Rust' => 'ghcr.io/parkervcp/games:rust'], [], 3)
            ->egg(14, 'Team Fortress 2', [], [], 2)
            ->egg(15, 'Ark: Survival Evolved', [], [], 2)
            ->egg(16, 'Garrys Mod', [], [], 2)
            ->egg(17, 'CS2', [], [], 2)
            ->egg(18, 'Valheim Dedicated Server', [], [], 3)
            ->egg(20, 'Terraria Vanilla', [], [], 4)
            ->egg(21, 'TShock', [], [], 4)
            ->egg(30, 'Minecraft Bedrock', [], [], 1);
        $this->integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true, 'api_version' => (string) $version], ['application_api_key' => 'ptla_' . str_repeat('a', 40)]);
    }

    private function importer(): PresetImporter
    {
        return $this->app->container()->get(PresetImporter::class);
    }

    private function integration(): \Nebrix\Integration\Integration
    {
        return $this->app->container()->get(IntegrationRepository::class)->find($this->integration) ?? throw new \RuntimeException('missing');
    }

    public function testNetPricesShowTheGrossPriceOrTheNextLowerOne(): void
    {
        foreach ([399, 499, 599, 699, 1299, 1399, 1699, 1799, 1899, 2199, 2299, 2499] as $gross) {
            $price = PresetImporter::netPrice($gross, 1900);
            self::assertTrue($price['exact'], (string) $gross);
            self::assertSame($gross, $price['net'] + Money::tax($price['net'], 1900));
            self::assertSame((int) round($gross / 1.19), $price['net'], 'net = gross / 1.19 rounded to the cent');
        }
        foreach (self::UNREACHABLE as $gross) {
            $price = PresetImporter::netPrice($gross, 1900);
            self::assertFalse($price['exact'], (string) $gross);
            self::assertSame($gross - 1, $price['gross'], 'The next lower price, never more than the target.');
            self::assertSame($price['gross'], $price['net'] + Money::tax($price['net'], 1900));
        }
        self::assertSame('garrys mod', PresetImporter::normalise("Garry's Mod"));
        self::assertSame('ark survival evolved', PresetImporter::normalise('ARK: Survival Evolved'));
        self::assertSame('valheim', PresetImporter::normalise('Valheim Dedicated Server'));
        self::assertSame('sponge spongevanilla', PresetImporter::normalise('Sponge (SpongeVanilla)'));
    }

    public function testPreviewShowsMatchesWithoutChangingAnything(): void
    {
        $this->setUpPanel();
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('/admin/games/preset', $this->get('/admin/games')->body());
        self::assertSame(200, $this->get('/admin/games/preset')->status());

        $page = $this->post('/admin/games/preset/preview', ['integration_id' => (string) $this->integration, 'location_id' => ''])->body();
        foreach (['Minecraft (Java)', 'Paper', 'Garry&#039;s Mod', 'Garrys Mod #16', 'CS2 #17', 'Ark: Survival Evolved #15', 'Valheim Dedicated Server #18', 'Assign an egg', 'Satisfactory', 'location #2', '/admin/games/preset/import'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'));
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_products'));
    }

    public function testImportCreatesGamesVariantsAndProductsWithPrices(): void
    {
        $this->setUpPanel();
        $this->actingAs($this->createUser(Role::ADMIN));
        $response = $this->post('/admin/games/preset/import', ['integration_id' => (string) $this->integration, 'location_id' => '2']);
        self::assertSame(200, $response->status());
        self::assertStringContainsString('created, active', $response->body());

        $games = $this->app->container()->get(GameRepository::class);
        self::assertSame(16, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'));
        $active = array_column($this->db->fetchAll('SELECT slug FROM nx_games WHERE is_active = 1 ORDER BY sort_order'), 'slug');
        self::assertSame(['minecraft', 'rust', 'team-fortress-2', 'ark-survival-evolved', 'garrys-mod', 'counter-strike-2', 'valheim', 'terraria'], $active);
        // Unmatched games and their products are inactive.
        $inactive = array_column($this->db->fetchAll('SELECT slug FROM nx_games WHERE is_active = 0 ORDER BY sort_order'), 'slug');
        self::assertSame(['satisfactory', 'palworld', 'project-zomboid', '7-days-to-die', 'factorio', 'enshrouded', 'unturned', 'dont-starve-together'], $inactive);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_products p JOIN nx_games g ON g.id = p.game_id WHERE g.is_active = 0 AND p.is_active = 1'));
        self::assertNull($this->db->fetchValue("SELECT egg_id FROM nx_games WHERE slug = 'satisfactory'"));

        // Minecraft: every matched egg is a variant with its loader; Paper is the default; Bedrock is not Java.
        $minecraft = $games->findActiveBySlug('minecraft') ?? [];
        self::assertSame([2, 'minecraft', 0, 1, 'paper'], [(int) $minecraft['egg_id'], $minecraft['query_protocol'], (int) $minecraft['query_port_offset'], (int) $minecraft['mods_enabled'], $minecraft['mod_loader']]);
        $variants = [];
        foreach ($this->app->container()->get(GameVariantRepository::class)->forGame((int) $minecraft['id']) as $variant) {
            $variants[$variant['name']] = [(int) $variant['egg_id'], $variant['mod_loader'], (int) $variant['is_default'], $variant['min_memory_mb'] !== null ? (int) $variant['min_memory_mb'] : null];
        }
        self::assertSame([
            'Paper' => [2, 'paper', 1, null], 'Vanilla' => [1, null, 0, null], 'Purpur' => [9, 'purpur', 0, null], 'Fabric' => [4, 'fabric', 0, 4096],
            'Forge' => [3, 'forge', 0, 6144], 'NeoForge' => [7, 'neoforge', 0, 6144], 'Sponge' => [8, null, 0, null], 'BungeeCord' => [5, 'bungeecord', 0, null], 'Velocity' => [6, 'velocity', 0, null],
        ], $variants);
        self::assertSame(['valheim', 1], [$this->db->fetchValue("SELECT LOWER(name) FROM nx_games WHERE slug = 'valheim'"), (int) $this->db->fetchValue("SELECT query_port_offset FROM nx_games WHERE slug = 'valheim'")]);
        self::assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_game_variants v JOIN nx_games g ON g.id = v.game_id WHERE g.slug = 'terraria'"));

        // Prices: net stored, gross ends on ,99 (or the next lower price where 19 % VAT cannot show it).
        $preset = $this->importer()->preset();
        $checked = 0;
        foreach ($preset['games'] as $definition) {
            foreach ($definition['packages'] as [$gb, $gross]) {
                $product = $this->db->fetchOne('SELECT * FROM nx_products WHERE slug = ?', [$definition['slug'] . '-' . $gb . 'gb']) ?? [];
                $shown = (int) $product['price'] + Money::tax((int) $product['price'], 1900);
                self::assertSame(in_array($gross, self::UNREACHABLE, true) ? $gross - 1 : $gross, $shown, $product['name']);
                self::assertSame(['monthly', 1900, 'EUR', 'Pakete', null], [$product['billing_cycle'], (int) $product['tax_rate_bp'], $product['currency'], $product['website_line'], $product['stock']]);
                self::assertSame(['quarterly' => 500, 'annually' => 1000], json_decode((string) $product['billing_cycles'], true));
                $checked++;
            }
        }
        self::assertSame(38, $checked);
        $mc4 = $this->app->container()->get(ProductRepository::class)->findBySlug('minecraft-4gb') ?? [];
        self::assertSame([419, 4096, 200, 20480, 2, 1, 0, 2], [(int) $mc4['price'], $mc4['provisioning_config']['memory_mb'], $mc4['provisioning_config']['cpu_percent'], $mc4['provisioning_config']['disk_mb'], $mc4['provisioning_config']['backups'], $mc4['provisioning_config']['databases'], $mc4['provisioning_config']['allocations'], $mc4['provisioning_config']['location_id']]);
        self::assertArrayNotHasKey('egg_id', $mc4['provisioning_config'], 'The egg comes from the game and its variants.');

        // Configurators: consistent, the base costs one euro more than the smallest package and every package is cheaper than the same configuration.
        foreach ($preset['games'] as $definition) {
            $configurator = $this->app->container()->get(ProductRepository::class)->findBySlug($definition['slug'] . '-konfigurator');
            if (!isset($definition['configurator'])) {
                self::assertNull($configurator);
                continue;
            }
            self::assertNotNull($configurator);
            self::assertTrue(ProductConfigurator::enabled($configurator), $definition['slug']);
            self::assertSame('Konfigurator', $configurator['website_line']);
            foreach ($definition['packages'] as [$gb, $gross, $cores, $disk, $backups, $databases, $ports]) {
                $price = ProductConfigurator::resolve($configurator, ['memory_gb' => (string) $gb, 'cpu_cores' => (string) $cores, 'disk_gb' => (string) $disk, 'backups' => (string) $backups, 'databases' => (string) $databases, 'ports' => (string) $ports])['price'];
                self::assertGreaterThan($gross, $price + Money::tax($price, 1900), $definition['slug'] . ' ' . $gb . ' GB');
            }
        }

        // Covers stored like uploads (random name, outside public/).
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.png$/', (string) $minecraft['image']);
        self::assertFileExists($this->imageDir . '/' . $minecraft['image']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.preset_imported'"));

        // The game picker lists the active games with their lowest price.
        $picker = $this->get('/products/gameserver')->body();
        self::assertStringContainsString('Minecraft (Java)', $picker);
        self::assertMatchesRegularExpression('/4[.,]99/', $picker);
        self::assertStringNotContainsString('Satisfactory', $picker, 'Inactive games are not shown.');
        $page = $this->get('/products/gameserver/minecraft')->body();
        self::assertMatchesRegularExpression('/16[.,]99/', $page);
        self::assertStringContainsString('>Paper<', $page, 'The software select of the cards.');
    }

    public function testNothingExistingIsOverwrittenAndASecondRunChangesNothing(): void
    {
        $this->setUpPanel();
        $games = $this->app->container()->get(GameRepository::class);
        $rust = $games->save(null, ['slug' => 'rust', 'name' => 'My Rust', 'is_active' => 1, 'sort_order' => 0, 'egg_id' => 99]);
        $this->websiteProduct('minecraft', 'Own Minecraft', 123, ['memory_mb' => 4096], ['slug' => 'minecraft-4gb']);

        $first = $this->importer()->apply($this->integration(), null, null, null);
        self::assertSame([15, 1], [$first['counts']['games'], $first['counts']['games_skipped']]);
        self::assertSame(['My Rust', 99], [$games->find($rust)['name'] ?? null, (int) ($games->find($rust)['egg_id'] ?? 0)]);
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_products WHERE slug LIKE 'rust-%'"), 'The products of an existing game are not added.');
        self::assertSame(123, (int) $this->db->fetchValue("SELECT price FROM nx_products WHERE slug = 'minecraft-4gb'"));
        self::assertNull($this->db->fetchValue("SELECT game_id FROM nx_products WHERE slug = 'minecraft-4gb'"));

        $games = (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games');
        $products = (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_products');
        $variants = (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants');
        $second = $this->importer()->apply($this->integration(), null, null, null);
        self::assertSame([0, 16, 0], [$second['counts']['games'], $second['counts']['games_skipped'], $second['counts']['products']]);
        self::assertSame([$games, $products, $variants], [(int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'), (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_products'), (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants')]);
    }

    public function testPterodactylOneMatchesEggsOfEveryNest(): void
    {
        $this->setUpPanel(1);
        $report = $this->importer()->preview($this->integration(), 2);
        $matched = [];
        foreach ($report['games'] as $game) {
            foreach ($game['matched'] as $egg) {
                $matched[$game['slug'] . ':' . $egg['variant']] = $egg['nest_id'];
            }
        }
        self::assertSame(1, $matched['minecraft:Paper'] ?? null);
        self::assertSame(3, $matched['rust:Rust'] ?? null);
        self::assertSame(2, $matched['garrys-mod:Garry\'s Mod'] ?? null);
        self::assertSame(4, $matched['terraria:TShock'] ?? null);
        self::assertSame(1, $report['generation']);
    }

    public function testLocationMustExistOrBeUnique(): void
    {
        $this->setUpPanel();
        try {
            $this->importer()->preview($this->integration(), 7);
            self::fail('Unknown location.');
        } catch (\RuntimeException $exception) {
            self::assertSame('The Pterodactyl location does not exist in this panel.', $exception->getMessage());
        }
        $this->panel->locations = [2 => 'fsn', 3 => 'nbg'];
        try {
            $this->importer()->preview($this->integration(), null);
            self::fail('Several locations.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Choose the Pterodactyl location', $exception->getMessage());
        }
        self::assertSame(3, $this->importer()->preview($this->integration(), 3)['location']);
    }

    public function testCliDryRunAndImport(): void
    {
        $this->setUpPanel();
        $command = $this->app->container()->get(GamesImportPresetCommand::class);
        $output = new class () extends Output {
            /** @var list<string> */
            public array $lines = [];

            public function line(string $message): void
            {
                $this->lines[] = $message;
            }

            public function error(string $message): void
            {
                $this->lines[] = '[error] ' . $message;
            }
        };

        self::assertSame(2, $command->run(Input::fromArgv(['--integration=abc']), $output));
        self::assertSame(0, $command->run(Input::fromArgv(['--integration=' . $this->integration, '--dry-run']), $output));
        $text = implode("\n", $output->lines);
        self::assertStringContainsString('Dry run', $text);
        self::assertStringContainsString('Minecraft 8 GB', $text);
        self::assertMatchesRegularExpression('/Minecraft 8 GB\s+net\s+€7\.55\s+gross\s+€8\.98 \(target €8\.99 not possible with 19 % VAT\)/u', $text);
        self::assertStringContainsString('INACTIVE – assign an egg', $text);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'), 'A dry run changes nothing.');

        self::assertSame(0, $command->run(Input::fromArgv(['--integration=' . $this->integration, '--location=2']), $output));
        self::assertSame(16, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.preset_imported' AND actor_id IS NULL"));
    }

    public function testAnImportThatStopsKeepsAndAuditsWhatWasCreated(): void
    {
        $this->setUpPanel();
        // The database refuses the second game (Rust).
        $this->app->container()->set(GameRepository::class, static fn ($c): GameRepository => new class ($c->get(\Nebrix\Database\Connection::class), $c->get(\Nebrix\Core\Clock::class)) extends GameRepository {
            public function save(?int $id, array $data, array $extra = []): int
            {
                if (($data['slug'] ?? null) === 'rust') {
                    throw new \PDOException('SQLSTATE[HY000]: General error: secret-sql-detail INSERT INTO nx_games');
                }

                return parent::save($id, $data, $extra);
            }
        });
        $this->actingAs($this->createUser(Role::ADMIN));
        $response = $this->post('/admin/games/preset/import', ['integration_id' => (string) $this->integration, 'location_id' => '2']);
        $this->assertRedirect($response, '/admin/games/preset');
        $page = $this->followRedirect($response)->body();
        self::assertStringContainsString('The import stopped because of an error.', $page);
        self::assertStringNotContainsString('secret-sql-detail', $page);
        self::assertStringNotContainsString('SQLSTATE', $page);

        // Minecraft was committed before (one transaction per game); nothing of Rust or the games after it.
        self::assertSame(['minecraft'], array_column($this->db->fetchAll('SELECT slug FROM nx_games'), 'slug'));
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_products WHERE slug LIKE 'rust-%'"));
        $audit = json_decode((string) $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE action = 'game.preset_imported'"), true);
        self::assertSame([1, 9, 5, false], [$audit['created']['games'] ?? null, $audit['created']['variants'] ?? null, $audit['created']['products'] ?? null, $audit['complete'] ?? null]);
    }

    public function testDatabaseErrorsAreNotShownToStaff(): void
    {
        $this->setUpPanel();
        $c = $this->app->container();
        $failing = new class ($c->get(Config::class), $c->get(\Nebrix\Database\Connection::class), $c->get(\Nebrix\Core\Clock::class), $c->get(GameRepository::class), $c->get(GameVariantRepository::class), $c->get(\Nebrix\Game\GameVariantService::class), $c->get(ProductRepository::class), $c->get(GameImageStore::class), $c->get(IntegrationManager::class), $c->get(\Nebrix\Audit\AuditLogger::class), $c->get(\Psr\Log\LoggerInterface::class)) extends PresetImporter {
            public function preview(\Nebrix\Integration\Integration $integration, ?int $locationId): array
            {
                throw new \PDOException('SQLSTATE[42S02]: Base table or view not found: secret-sql-detail');
            }
        };
        $c->set(PresetImporter::class, static fn (): PresetImporter => $failing);
        $this->actingAs($this->createUser(Role::ADMIN));
        $page = $this->post('/admin/games/preset/preview', ['integration_id' => (string) $this->integration, 'location_id' => ''])->body();
        self::assertStringContainsString('The preset could not be processed. Details are in the log.', $page);
        self::assertStringNotContainsString('secret-sql-detail', $page);
        $this->assertRedirect($this->post('/admin/games/preset/import', ['integration_id' => (string) $this->integration]), '/admin/games/preset');
        self::assertStringNotContainsString('secret-sql-detail', $this->get('/admin/games/preset')->body());
    }

    public function testOnlyStaffWithProductManagementImport(): void
    {
        $this->setUpPanel();
        $this->actingAs($this->staffWith(['products.view']));
        self::assertSame(403, $this->get('/admin/games/preset')->status());
        self::assertSame(403, $this->post('/admin/games/preset/preview', ['integration_id' => (string) $this->integration])->status());
        self::assertSame(403, $this->post('/admin/games/preset/import', ['integration_id' => (string) $this->integration])->status());
        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->post('/admin/games/preset/import', ['integration_id' => (string) $this->integration])->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'));
        self::assertSame([], $this->http->history, 'No request reached the panel.');
    }
}
