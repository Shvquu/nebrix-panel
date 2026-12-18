<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use GuzzleHttp\ClientInterface;
use Nebrix\Auth\Role;
use Nebrix\Catalog\Location\LocationChoice;
use Nebrix\Catalog\Location\PterodactylLocationSync;
use Nebrix\Core\Config;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakePterodactyl;

/**
 * Game server locations taken over from Pterodactyl: locations with a
 * usable node become shop locations and every game server product of the
 * panel offers them – without editing products. Admin edits of locations
 * and products set by hand are respected. Fake panel only.
 */
final class PterodactylLocationSyncTest extends FeatureTestCase
{
    private FakePterodactyl $panel;

    private int $integration;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->panel = new FakePterodactyl($http, 2);
        $this->panel->locations = [2 => 'de-fsn', 5 => 'fi-hel', 7 => 'ams1'];
        $this->panel->nodes = [
            1 => ['location_id' => 2, 'maintenance_mode' => false],
            2 => ['location_id' => 5, 'maintenance_mode' => false],
            3 => ['location_id' => 7, 'maintenance_mode' => true],
        ];
        $this->integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true, 'api_version' => '2'], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $this->product = $this->gameProduct('Minecraft 4 GB', $this->integration);
    }

    private function gameProduct(string $name, ?int $integration, string $category = 'minecraft'): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => $category, 'name' => $name, 'slug' => strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $name)), 'price' => 499, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 1, 'integration_id' => $integration,
            'provisioning_config' => ['egg_id' => 5, 'location_id' => 2, 'memory_mb' => 4096, 'swap_mb' => 0, 'disk_mb' => 20480, 'cpu_percent' => 200, 'io' => 500, 'databases' => 0, 'allocations' => 0, 'backups' => 1],
        ]);
    }

    private function sync(): PterodactylLocationSync
    {
        return $this->app->container()->get(PterodactylLocationSync::class);
    }

    /** @return array<string, array<string, mixed>> offers of the product by location code */
    private function offers(int $productId): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT l.code, l.name, l.country, pl.is_active, pl.is_auto, pl.provisioning_config FROM nx_product_locations pl JOIN nx_locations l ON l.id = pl.location_id WHERE pl.product_id = ?', [$productId]) as $row) {
            $rows[(string) $row['code']] = $row;
        }

        return $rows;
    }

    public function testNothingHappensUntilItIsSwitchedOn(): void
    {
        self::assertSame(0, $this->sync()->run()['panels']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_locations'));
    }

    public function testAdminSwitchesItOnAndEveryGameServerProductOffersThePanelLocations(): void
    {
        $other = $this->gameProduct('Minecraft 8 GB', $this->integration);
        $vps = $this->gameProduct('VPS', null, 'vps');
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('Game server locations from Pterodactyl', $this->get('/admin/locations')->body());

        $this->post('/admin/locations/pterodactyl', ['enabled' => '1']);
        $this->app->container()->get(SettingsRepository::class)->flush();
        self::assertTrue($this->sync()->enabled());

        // All three panel locations exist; the one with only a node in maintenance is not offered.
        $locations = $this->db->fetchAll('SELECT code, name, country, external_id FROM nx_locations ORDER BY external_id');
        self::assertSame(['Location de-fsn', 'Location fi-hel', 'Location ams1'], array_column($locations, 'name'));
        self::assertSame(['DE', 'FI', 'DE'], array_column($locations, 'country'));
        foreach ([$this->product, $other] as $productId) {
            $offers = $this->offers($productId);
            self::assertSame(['ptero' . $this->integration . '-de-fsn', 'ptero' . $this->integration . '-fi-hel'], array_keys($offers));
            self::assertSame(['location_id' => 5], json_decode((string) $offers['ptero' . $this->integration . '-fi-hel']['provisioning_config'], true));
            self::assertSame(1, (int) $offers['ptero' . $this->integration . '-fi-hel']['is_auto']);
        }
        self::assertSame([], $this->offers($vps));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'locations.pterodactyl_sync'"));

        // The order uses the panel location of the chosen location.
        $product = $this->app->container()->get(ProductRepository::class)->find($this->product);
        $choice = $this->app->container()->get(LocationChoice::class);
        $helsinki = (int) $this->db->fetchValue('SELECT id FROM nx_locations WHERE external_id = 5');
        self::assertSame(5, (int) LocationChoice::effectiveProduct($product, $choice->resolve($product, (string) $helsinki))['provisioning_config']['location_id']);
    }

    public function testChangesInThePanelFollowButAdminEditsStay(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set(PterodactylLocationSync::SETTING, true);
        $this->sync()->run();
        $helsinki = (int) $this->db->fetchValue('SELECT id FROM nx_locations WHERE external_id = 5');
        $this->db->update('nx_locations', ['name' => 'Helsinki', 'country' => 'FI'], ['id' => $helsinki]);

        // Helsinki goes into maintenance, Amsterdam gets a usable node.
        $this->panel->nodes[2]['maintenance_mode'] = true;
        $this->panel->nodes[3]['maintenance_mode'] = false;
        $result = $this->sync()->run();
        self::assertSame(['panels' => 1, 'created' => 0, 'offered' => 1, 'withdrawn' => 1, 'errors' => []], $result);
        $offers = $this->offers($this->product);
        self::assertSame(0, (int) $offers['ptero' . $this->integration . '-fi-hel']['is_active']);
        self::assertSame(1, (int) $offers['ptero' . $this->integration . '-ams1']['is_active']);
        self::assertSame('Helsinki', $offers['ptero' . $this->integration . '-fi-hel']['name'], 'The admin name is kept.');

        // Back again: offered again; nothing to do on a second run.
        $this->panel->nodes[2]['maintenance_mode'] = false;
        self::assertSame(1, $this->sync()->run()['offered']);
        self::assertSame(['panels' => 1, 'created' => 0, 'offered' => 0, 'withdrawn' => 0, 'errors' => []], $this->sync()->run());
    }

    public function testProductsSetByHandAreLeftAloneUntilSwitchedBack(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set(PterodactylLocationSync::SETTING, true);
        $this->sync()->run();
        $falkenstein = (int) $this->db->fetchValue('SELECT id FROM nx_locations WHERE external_id = 2');
        $this->actingAs($this->createUser(Role::ADMIN));

        // Only Falkenstein, saved by hand.
        $this->post('/admin/products/' . $this->product . '/locations', ['offered' => [$falkenstein => '1'], 'sort' => [$falkenstein => '0']]);
        self::assertSame(['ptero' . $this->integration . '-de-fsn'], array_keys($this->offers($this->product)));
        self::assertFalse($this->sync()->isAutomatic($this->product));
        $this->panel->nodes[3]['maintenance_mode'] = false;
        $this->sync()->run();
        self::assertSame(['ptero' . $this->integration . '-de-fsn'], array_keys($this->offers($this->product)));
        self::assertStringContainsString('Take over from Pterodactyl again', $this->get('/admin/products/' . $this->product . '/locations')->body());

        $this->post('/admin/products/' . $this->product . '/locations/automatic');
        self::assertTrue($this->sync()->isAutomatic($this->product));
        self::assertCount(3, array_filter($this->offers($this->product), static fn (array $offer): bool => (int) $offer['is_active'] === 1));
    }

    public function testAnUnreachablePanelKeepsItsOffers(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set(PterodactylLocationSync::SETTING, true);
        $this->sync()->run();
        $this->panel->failLocations = 502;
        $this->panel->nodes[2]['maintenance_mode'] = true;

        $result = $this->sync()->run();
        self::assertSame(0, $result['panels']);
        self::assertCount(1, $result['errors']);
        self::assertStringStartsWith('Games: ', $result['errors'][0]);
        self::assertCount(2, array_filter($this->offers($this->product), static fn (array $offer): bool => (int) $offer['is_active'] === 1));
    }

    public function testGuessesTheCountryFromTheShortCode(): void
    {
        self::assertSame('DE', PterodactylLocationSync::guessCountry('de-fsn'));
        self::assertSame('FI', PterodactylLocationSync::guessCountry('FI.hel'));
        self::assertSame('NL', PterodactylLocationSync::guessCountry('nl1'));
        self::assertSame('US', PterodactylLocationSync::guessCountry('us'));
        self::assertSame('DE', PterodactylLocationSync::guessCountry('fsn1'), 'Three letters are no country.');
        self::assertSame('DE', PterodactylLocationSync::guessCountry('xx-1'), 'Unknown codes fall back to Germany.');
    }
}
