<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Api\Resource;
use Nebrix\Auth\Role;
use Nebrix\Catalog\Location\LocationChoice;
use Nebrix\Catalog\Location\LocationRepository;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Payment\PaymentService;
use Nebrix\Provisioning\ProvisioningService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Service\ServiceChangeService;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Locations (data centres): servers in Finland next to Germany. The shop
 * offers the product's locations, the order keeps the choice (never
 * trusting the browser), the service is created with the location's
 * integration and placement values, package changes stay in the location,
 * and the administration manages locations and their assignment.
 * No remote system is called (products without automatic provisioning).
 */
final class LocationTest extends FeatureTestCase
{
    private int $germanCluster;

    private int $finnishCluster;

    private int $falkenstein;

    private int $helsinki;

    private int $product;

    private function setUpCatalog(): void
    {
        $integrations = $this->app->container()->get(IntegrationRepository::class);
        $this->germanCluster = $integrations->create('proxmox', 'Cluster DE', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => 'secret-de']);
        $this->finnishCluster = $integrations->create('proxmox', 'Cluster FI', true, ['base_url' => 'https://203.0.113.11:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => 'secret-fi']);
        $locations = $this->app->container()->get(LocationRepository::class);
        $this->falkenstein = $locations->create(['code' => 'fsn1', 'name' => 'Falkenstein', 'city' => null, 'country' => 'DE', 'description' => null, 'is_active' => true, 'sort_order' => 0]);
        $this->helsinki = $locations->create(['code' => 'hel1', 'name' => 'Helsinki', 'city' => null, 'country' => 'FI', 'description' => 'Low latency to the Nordics', 'is_active' => true, 'sort_order' => 1]);
        $this->product = $this->vps('KVM M', 'kvm-m', 900);
        $this->offer($this->product, [
            ['location_id' => $this->falkenstein, 'integration_id' => null, 'config' => [], 'is_active' => true, 'sort_order' => 0],
            ['location_id' => $this->helsinki, 'integration_id' => $this->finnishCluster, 'config' => ['node' => 'pve-hel', 'storage' => 'nvme-hel'], 'is_active' => true, 'sort_order' => 1],
        ]);
    }

    private function vps(string $name, string $slug, int $price, string $group = 'kvm'): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'vps', 'name' => $name, 'slug' => $slug, 'price' => $price, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0,
            'integration_id' => $this->germanCluster, 'upgrade_group' => $group,
            'provisioning_config' => ['node' => 'pve-fsn', 'template_vmid' => 9000, 'storage' => 'local-lvm', 'cores' => 2, 'memory_mb' => 4096, 'disk_gb' => 50, 'bridge' => 'vmbr0'],
        ]);
    }

    /**
     * @param list<array{location_id: int, integration_id: int|null, config: array<string, mixed>, is_active: bool, sort_order: int}> $offers
     */
    private function offer(int $productId, array $offers): void
    {
        $this->app->container()->get(LocationRepository::class)->saveForProduct($productId, $offers);
    }

    /**
     * @param array<string, string> $data
     */
    private function order(array $data = [], string $slug = 'kvm-m'): \Nebrix\Http\Response
    {
        return $this->post('/store/' . $slug, $data + ['accept_terms' => '1', 'start_immediately' => '1', 'hostname' => 'web1']);
    }

    private function orders(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders');
    }

    private function fulfil(int $orderId): int
    {
        $invoice = $this->db->fetchOne('SELECT id, total FROM nx_invoices WHERE order_id = ?', [$orderId]) ?? [];
        $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-' . $orderId, (int) $invoice['id'], (int) $invoice['total'], 'EUR');
        $this->app->container()->get(ProvisioningService::class)->fulfilOrder($orderId);

        return (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$orderId]);
    }

    public function testTheShopOffersTheLocationsAndTheServiceIsCreatedInTheChosenOne(): void
    {
        $this->setUpCatalog();
        $this->actingAs($this->createUser());

        $store = $this->get('/store')->body();
        self::assertStringContainsString('Falkenstein', $store);
        self::assertStringContainsString('Helsinki', $store);
        self::assertStringContainsString("\u{1F1EB}\u{1F1EE}", $store, 'The Finnish flag is shown on the card.');

        $page = $this->get('/store/kvm-m')->body();
        self::assertMatchesRegularExpression('#<input type="radio" name="location" value="' . $this->falkenstein . '" checked>#', $page, 'The first location is preselected.');
        self::assertStringContainsString('value="' . $this->helsinki . '"', $page);
        self::assertStringContainsString('Low latency to the Nordics', $page);
        // A choice carried over from a link is preselected.
        self::assertMatchesRegularExpression('#value="' . $this->helsinki . '" checked#', $this->get('/store/kvm-m', ['location' => (string) $this->helsinki])->body());

        $this->assertRedirect($this->order(['location' => (string) $this->helsinki]), '/invoices/' . $this->db->fetchValue('SELECT MAX(id) FROM nx_invoices'));
        $item = $this->db->fetchOne('SELECT * FROM nx_order_items ORDER BY id DESC LIMIT 1') ?? [];
        self::assertSame($this->helsinki, (int) $item['location_id']);
        self::assertSame('Helsinki (Finland)', $item['location_name']);
        self::assertStringContainsString('Location: Helsinki (Finland)', (string) $item['description']);
        self::assertSame(900, (int) $item['unit_price'], 'The price is the same in every location.');

        $service = $this->app->container()->get(ServiceRepository::class)->find($this->fulfil((int) $item['order_id']));
        self::assertNotNull($service);
        self::assertSame($this->finnishCluster, $service->integrationId, 'The location\'s cluster provisions the server.');
        self::assertSame('pve-hel', $service->config('node'));
        self::assertSame('nvme-hel', $service->config('storage'));
        self::assertSame(9000, $service->config('template_vmid'), 'Values the location does not set come from the product.');
        self::assertSame($this->helsinki, (int) $service->attributes['location_id']);
        self::assertSame('Helsinki (Finland)', $service->attributes['location_name']);
        self::assertStringContainsString('Helsinki (Finland)', $this->get('/services/' . $service->id)->body());

        // API resources show the location.
        self::assertSame(['id' => $this->helsinki, 'name' => 'Helsinki (Finland)'], Resource::service($service)['location']);
    }

    public function testWithoutAChoiceTheFirstLocationIsUsed(): void
    {
        $this->setUpCatalog();
        $this->actingAs($this->createUser());
        $this->order();
        $item = $this->db->fetchOne('SELECT * FROM nx_order_items ORDER BY id DESC LIMIT 1') ?? [];
        self::assertSame($this->falkenstein, (int) $item['location_id']);
        $service = $this->app->container()->get(ServiceRepository::class)->find($this->fulfil((int) $item['order_id']));
        self::assertNotNull($service);
        self::assertSame($this->germanCluster, $service->integrationId, 'No integration of its own: the product\'s.');
        self::assertSame('pve-fsn', $service->config('node'));
    }

    public function testTamperedLocationChoicesAreRefused(): void
    {
        $this->setUpCatalog();
        $locations = $this->app->container()->get(LocationRepository::class);
        $other = $locations->create(['code' => 'ash1', 'name' => 'Ashburn', 'city' => null, 'country' => 'US', 'description' => null, 'is_active' => true, 'sort_order' => 2]);
        $this->actingAs($this->createUser());

        foreach ([(string) $other, '999999', 'abc', '-1', '1 OR 1=1'] as $value) {
            $this->order(['location' => $value]);
            self::assertSame(0, $this->orders(), 'Refused: ' . $value);
        }
        // A location that was deactivated (globally or for the product) can no longer be ordered.
        $locations->update($this->helsinki, ['is_active' => false]);
        $this->order(['location' => (string) $this->helsinki]);
        self::assertSame(0, $this->orders());
        self::assertStringNotContainsString('value="' . $this->helsinki . '"', $this->get('/store/kvm-m')->body());

        // A product without locations accepts no location.
        $this->vps('KVM S', 'kvm-s', 500);
        $this->order(['location' => (string) $this->falkenstein], 'kvm-s');
        self::assertSame(0, $this->orders());
        $this->order([], 'kvm-s');
        self::assertSame(1, $this->orders(), 'Products without locations are ordered as before.');
        self::assertNull($this->db->fetchValue('SELECT location_id FROM nx_order_items ORDER BY id DESC LIMIT 1'));
    }

    public function testALocationWithdrawnAfterTheCartIsRefusedAtTheCheckout(): void
    {
        $this->setUpCatalog();
        $this->actingAs($this->createUser());
        $this->post('/cart/items', ['product_id' => (string) $this->product, 'hostname' => 'web1', 'location' => (string) $this->helsinki]);
        $input = json_decode((string) $this->db->fetchValue('SELECT options FROM nx_cart_items ORDER BY id DESC LIMIT 1'), true);
        self::assertSame((string) $this->helsinki, $input['location'] ?? null, 'The cart keeps the location.');
        self::assertStringContainsString('Helsinki', $this->get('/cart')->body());

        $this->offer($this->product, [['location_id' => $this->falkenstein, 'integration_id' => null, 'config' => [], 'is_active' => true, 'sort_order' => 0]]);
        $this->post('/cart/checkout', ['accept_terms' => '1', 'start_immediately' => '1', 'total' => '1071']);
        self::assertSame(0, $this->orders(), 'The checkout does not move the order to another data centre.');
    }

    public function testPackageChangesStayInTheLocation(): void
    {
        $this->setUpCatalog();
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->order(['location' => (string) $this->helsinki]);
        $serviceId = $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $this->db->run("UPDATE nx_services SET status = 'active', remote = ? WHERE id = ?", [json_encode(['node' => 'pve-hel', 'vmid' => 101]), $serviceId]);

        $both = $this->vps('KVM L', 'kvm-l', 1500);
        $this->offer($both, [
            ['location_id' => $this->falkenstein, 'integration_id' => null, 'config' => [], 'is_active' => true, 'sort_order' => 0],
            ['location_id' => $this->helsinki, 'integration_id' => $this->finnishCluster, 'config' => ['node' => 'pve-hel'], 'is_active' => true, 'sort_order' => 1],
        ]);
        $germanOnly = $this->vps('KVM XL', 'kvm-xl', 2500);
        $this->offer($germanOnly, [['location_id' => $this->falkenstein, 'integration_id' => null, 'config' => [], 'is_active' => true, 'sort_order' => 0]]);
        $noLocations = $this->vps('KVM XXL', 'kvm-xxl', 3500);
        $otherCluster = $this->vps('KVM L2', 'kvm-l2', 1600);
        $this->offer($otherCluster, [['location_id' => $this->helsinki, 'integration_id' => null, 'config' => [], 'is_active' => true, 'sort_order' => 0]]);

        $service = $this->app->container()->get(ServiceRepository::class)->find($serviceId);
        self::assertNotNull($service);
        $targets = array_map(static fn (array $target): int => (int) $target['product']['id'], $this->app->container()->get(ServiceChangeService::class)->adminTargets($service, $customer));
        self::assertContains($both, $targets);
        self::assertNotContains($germanOnly, $targets, 'Not offered in Helsinki.');
        self::assertNotContains($noLocations, $targets, 'A product without locations cannot take a service of a location.');
        self::assertNotContains($otherCluster, $targets, 'Offered in Helsinki, but through another cluster.');
    }

    public function testTheAdministrationManagesLocations(): void
    {
        $this->setUpCatalog();
        $this->actingAs($this->createUser(Role::ADMIN));

        self::assertStringContainsString('Helsinki', $this->get('/admin/locations')->body());
        $page = $this->get('/admin/products/' . $this->product . '/locations')->body();
        self::assertStringContainsString('value="pve-hel"', $page);
        self::assertStringContainsString('name="offered[' . $this->helsinki . ']" value="1" checked', $page);
        self::assertStringContainsString('/admin/products/' . $this->product . '/locations', $this->get('/admin/products/' . $this->product . '/edit')->body());
        $this->post('/admin/locations', ['name' => 'Stockholm', 'code' => 'sto1', 'country' => 'XX', 'is_active' => '1']);
        self::assertNull($this->db->fetchValue("SELECT id FROM nx_locations WHERE code = 'sto1'"), 'Unknown countries are refused.');
        $this->post('/admin/locations', ['name' => 'Stockholm', 'code' => 'hel1', 'country' => 'SE', 'is_active' => '1']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_locations WHERE code = 'hel1'"), 'Codes are unique.');
        $this->post('/admin/locations', ['name' => 'Stockholm', 'code' => 'sto1', 'country' => 'SE', 'is_active' => '1']);
        $stockholm = (int) $this->db->fetchValue("SELECT id FROM nx_locations WHERE code = 'sto1'");
        self::assertGreaterThan(0, $stockholm);

        // Assignment: integrations of another type and invalid placement values are refused.
        $plesk = $this->app->container()->get(IntegrationRepository::class)->create('plesk', 'Web', true, ['base_url' => 'https://203.0.113.12:8443', 'verify_tls' => true], ['api_key' => 'k']);
        $this->post('/admin/products/' . $this->product . '/locations', ['offered' => [(string) $stockholm => '1'], 'integration' => [(string) $stockholm => (string) $plesk]]);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_product_locations WHERE product_id = ?', [$this->product]));
        $this->post('/admin/products/' . $this->product . '/locations', ['offered' => [(string) $stockholm => '1'], 'placement' => [(string) $stockholm => ['template_vmid' => 'abc']]]);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_product_locations WHERE product_id = ?', [$this->product]));

        // Ordered locations are kept (inactive) when they are unticked; others are removed.
        $this->actingAs($customer = $this->createUser());
        $this->order(['location' => (string) $this->helsinki]);
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('Location: Helsinki (Finland)', $this->get('/admin/orders/' . $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'))->body());
        $this->post('/admin/products/' . $this->product . '/locations', [
            'offered' => [(string) $stockholm => '1'],
            'placement' => [(string) $stockholm => ['node' => 'pve-sto', 'template_vmid' => '9100']],
            'sort' => [(string) $stockholm => '5'],
        ]);
        $rows = [];
        foreach ($this->db->fetchAll('SELECT location_id, is_active, integration_id, provisioning_config FROM nx_product_locations WHERE product_id = ?', [$this->product]) as $row) {
            $rows[(int) $row['location_id']] = $row;
        }
        self::assertArrayNotHasKey($this->falkenstein, $rows, 'Never ordered: removed.');
        self::assertSame(0, (int) $rows[$this->helsinki]['is_active'], 'Ordered: kept for its services, no longer offered.');
        self::assertSame($this->finnishCluster, (int) $rows[$this->helsinki]['integration_id']);
        self::assertSame(1, (int) $rows[$stockholm]['is_active']);
        self::assertSame(['node' => 'pve-sto', 'template_vmid' => 9100], json_decode((string) $rows[$stockholm]['provisioning_config'], true));

        // A location in use cannot be deleted, an unused one can.
        $this->post('/admin/locations/' . $stockholm . '/delete');
        self::assertNotNull($this->db->fetchValue('SELECT id FROM nx_locations WHERE id = ?', [$stockholm]));
        $this->post('/admin/locations/' . $this->falkenstein . '/delete');
        self::assertNull($this->db->fetchValue('SELECT id FROM nx_locations WHERE id = ?', [$this->falkenstein]));

        // Customers cannot manage locations.
        $this->actingAs($customer);
        self::assertSame(403, $this->post('/admin/locations', ['name' => 'X', 'code' => 'x1', 'country' => 'DE'])->status());
    }

    public function testProductsOfOtherCategoriesAndGameServersFollowTheirRules(): void
    {
        self::assertFalse(LocationChoice::supports('domain'));
        self::assertTrue(LocationChoice::supports('minecraft'));
        // Only placement values are taken from a location – never resources or prices.
        $product = ['category' => 'vps', 'integration_id' => 1, 'provisioning_config' => ['node' => 'a', 'cores' => 2]];
        $placed = LocationChoice::effectiveProduct($product, ['offer_integration_id' => 7, 'offer_config' => ['node' => 'b', 'cores' => 64, 'cfg_price_core' => '0.01']]);
        self::assertSame(7, $placed['integration_id']);
        self::assertSame(['node' => 'b', 'cores' => 2], $placed['provisioning_config']);
        self::assertSame($product, LocationChoice::effectiveProduct($product, null));
    }
}
