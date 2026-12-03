<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use Nebrix\Dashboard\OsLogo;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Visual service cards of the service list and the dashboard: game covers,
 * operating system logos, addresses with copy buttons, SSH command, domain
 * expiry – escaped, without inline code and only for visible services.
 */
final class ServiceCardsTest extends FeatureTestCase
{
    use DashboardHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
    }

    private function template(string $name, string $type = 'kvm', ?string $cloudUser = null): int
    {
        $integration = $this->app->container()->get(IntegrationRepository::class)->create('proxmox', 'PVE ' . bin2hex(random_bytes(3)), true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'a@pve!b', 'verify_tls' => true], ['token_secret' => 'x']);

        return $this->db->insert('nx_server_templates', ['integration_id' => $integration, 'name' => $name, 'icon' => 'server', 'type' => $type, 'source' => '9000', 'cloud_init_user' => $cloudUser, 'ssh_keys' => 1, 'sort_order' => 0, 'is_active' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    private function game(string $name, bool $active, string $image): int
    {
        return $this->db->insert('nx_games', ['slug' => strtolower($name), 'name' => $name, 'image' => $image, 'is_active' => $active ? 1 : 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    public function testServerCardsShowOperatingSystemAddressesAndSshCommand(): void
    {
        $owner = $this->createUser();
        $debian = $this->template('Debian 12', 'kvm', 'debian');
        $windows = $this->template('Windows Server 2022');
        $vps = $this->service($owner, ['name' => 'VPS M', 'config' => ['_options' => ['hostname' => 'web01']]], ['template_id' => $debian, 'ipv4' => '203.0.113.10/24', 'ipv6' => '2001:db8::10/64']);
        $this->service($owner, ['name' => 'VPS L', 'config' => ['_options' => ['hostname' => 'win01']]], ['template_id' => $windows, 'ipv4' => '203.0.113.12/24']);
        $this->service($owner, ['category' => 'lxc', 'name' => 'Container', 'config' => ['ostemplate' => 'local:vztmpl/ubuntu-24.04-standard_24.04-2_amd64.tar.zst', '_options' => ['hostname' => 'db01']]], ['ipv4' => '203.0.113.11/24']);
        $this->service($owner, ['name' => 'Old server', 'status' => 'terminated'], ['ipv4' => '203.0.113.99/24']);
        $this->actingAs($owner);

        $page = $this->get('/services');
        self::assertSame(200, $page->status());
        $body = $page->body();
        self::assertNoInlineCode($body);
        self::assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/css/dashboard\.css\?v=[0-9a-f]+">#', $body);
        self::assertMatchesRegularExpression('#<script src="/assets/js/dashboard/cards\.js\?v=[0-9a-f]+" defer></script>#', $body);
        self::assertStringContainsString('data-service-card="' . $vps . '"', $body);
        self::assertStringContainsString('Debian 12', $body, 'Operating system from the template.');
        self::assertStringContainsString('data-copy-text="203.0.113.10"', $body, 'IPv4 without the prefix length.');
        self::assertStringContainsString('data-copy-text="2001:db8::10"', $body);
        self::assertStringContainsString('data-copy-text="web01"', $body);
        self::assertStringContainsString('data-copy-text="ssh debian@203.0.113.10"', $body, 'The cloud-init user of the template.');
        self::assertStringContainsString('data-copy-text="ssh root@203.0.113.11"', $body, 'Containers: root.');
        self::assertStringContainsString('Ubuntu', $body, 'Operating system from the container image.');
        self::assertStringNotContainsString('ssh root@203.0.113.12', $body, 'No SSH command for Windows.');
        self::assertStringContainsString('aria-label="Copy SSH command"', $body);
        self::assertStringNotContainsString('203.0.113.99', $body, 'No addresses of ended services.');
        self::assertStringContainsString('role="status"', $body, 'Copy feedback for screen readers.');
        self::assertStringContainsString('data-view-panel="table"', $body, 'Table view.');
    }

    public function testGameDomainAndVoiceCards(): void
    {
        $owner = $this->createUser();
        $cover = str_repeat('a', 32) . '.png';
        $hidden = str_repeat('b', 32) . '.png';
        $minecraft = $this->game('Minecraft', true, $cover);
        $retired = $this->game('Retired', false, $hidden);
        $this->service($owner, ['category' => 'minecraft', 'name' => 'Minecraft M', 'game_id' => $minecraft, 'game_name' => 'Minecraft'], ['address' => '203.0.113.50:25565']);
        $this->service($owner, ['category' => 'minecraft', 'name' => 'Old game', 'game_id' => $retired, 'game_name' => 'Retired'], ['address' => 'evil"><b>x</b>:1']);
        $this->service($owner, ['category' => 'domain', 'name' => 'beispiel.de', 'next_due_at' => '2026-12-11 00:00:00', 'config' => ['_options' => ['domain' => 'beispiel.de']]]);
        $ts = $this->app->container()->get(IntegrationRepository::class)->create('teamspeak', 'TS', true, ['host' => '203.0.113.40', 'query_port' => 10011, 'query_user' => 'serveradmin', 'voice_host' => 'ts.example.com', 'port_min' => 9987, 'port_max' => 9999], ['query_password' => 'x']);
        $this->service($owner, ['category' => 'teamspeak', 'name' => 'TS', 'integration_id' => $ts], ['port' => 9988]);
        $this->actingAs($owner);

        $body = $this->get('/services')->body();
        self::assertStringContainsString('src="/media/games/' . $cover . '"', $body, 'Cover of the game.');
        self::assertStringNotContainsString($hidden, $body, 'Covers of inactive games are not public.');
        self::assertStringContainsString('Game server · Minecraft', $body);
        self::assertStringContainsString('data-copy-text="203.0.113.50:25565"', $body);
        self::assertStringNotContainsString('<b>x</b>', $body, 'Invalid addresses are not shown.');
        self::assertStringContainsString('data-copy-text="ts.example.com:9988"', $body);
        self::assertStringContainsString('data-copy-text="beispiel.de"', $body);
        self::assertStringContainsString('in 10 days', $body, 'Days until the domain expires.');
        self::assertStringContainsString('badge-warning', $body);
        self::assertStringContainsString('<td data-priority="2">Game server · Minecraft</td>', $body, 'Table view with the kind of service.');
    }

    public function testSharedServicesAppearAsCardsWithTheirOwner(): void
    {
        $owner = $this->createUser(attributes: ['company' => 'ACME <GmbH>']);
        $member = $this->createUser();
        $shared = $this->service($owner, ['name' => 'Shared server'], ['ipv4' => '203.0.113.20/24']);
        $this->service($owner, ['name' => 'Private server'], ['ipv4' => '203.0.113.21/24']);
        $this->member($owner, $member, ['services.view'], [$shared]);
        $this->actingAs($member);

        $body = $this->get('/services')->body();
        self::assertStringContainsString('data-service-card="' . $shared . '"', $body);
        self::assertStringContainsString('Shared by ACME &lt;GmbH&gt;', $body, 'Owner name escaped.');
        self::assertStringNotContainsString('Private server', $body);
        self::assertStringNotContainsString('203.0.113.21', $body);
    }

    public function testTheRowMenuFollowsThePermissions(): void
    {
        $owner = $this->createUser();
        $integration = $this->app->container()->get(IntegrationRepository::class)->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'a@pve!b', 'verify_tls' => true], ['token_secret' => 'x']);
        $server = $this->service($owner, ['name' => 'Server', 'integration_id' => $integration, 'config' => ['node' => 'pve1']], ['node' => 'pve1', 'vmid' => 100, 'type' => 'qemu', 'step' => 'done']);
        $this->app->container()->get(ServiceRepository::class)->setCredentials($server, ['user' => 'root', 'password' => 'secret-value']);
        $domain = $this->service($owner, ['category' => 'domain', 'name' => 'example.de']);
        $this->actingAs($owner);

        $body = $this->get('/services')->body();
        self::assertStringContainsString('id="service-menu-' . $server . '"', $body, 'Row action menu.');
        self::assertStringContainsString('href="/services/' . $server . '/console"', $body);
        self::assertStringContainsString('href="/services/' . $server . '/credentials"', $body);
        self::assertStringNotContainsString('href="/services/' . $domain . '/console"', $body, 'No console for domains.');
        self::assertStringNotContainsString('href="/services/' . $domain . '/credentials"', $body);
        self::assertStringNotContainsString('secret-value', $body);
        self::assertStringContainsString('data-label-edit', $body);

        $viewer = $this->createUser();
        $this->member($owner, $viewer, ['services.view'], [$server]);
        $this->actingAs($viewer);
        $body = $this->get('/services')->body();
        self::assertStringContainsString('href="/services/' . $server . '"', $body);
        self::assertStringNotContainsString('href="/services/' . $server . '/console"', $body, 'View permission only: no console.');
        self::assertStringNotContainsString('href="/services/' . $server . '/credentials"', $body);
        self::assertStringNotContainsString('data-label-edit', $body);

        $manager = $this->createUser();
        $this->member($owner, $manager, ['services.view', 'services.manage', 'services.credentials'], [$server]);
        $this->actingAs($manager);
        $body = $this->get('/services')->body();
        self::assertStringContainsString('href="/services/' . $server . '/console"', $body);
        self::assertStringContainsString('href="/services/' . $server . '/credentials"', $body);
    }

    public function testCustomerGroupsWithoutServiceManagementGetNoConsoleAndNoSelection(): void
    {
        $owner = $this->createUser();
        $integration = $this->app->container()->get(IntegrationRepository::class)->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'a@pve!b', 'verify_tls' => true], ['token_secret' => 'x']);
        $server = $this->service($owner, ['name' => 'Server', 'integration_id' => $integration, 'config' => ['node' => 'pve1']], ['node' => 'pve1', 'vmid' => 100, 'type' => 'qemu', 'step' => 'done']);
        $manager = $this->createUser();
        $this->member($owner, $manager, ['services.view', 'services.manage'], [$server]);

        $this->actingAs($owner);
        $body = $this->get('/services')->body();
        self::assertStringContainsString('href="/services/' . $server . '/console"', $body);
        self::assertMatchesRegularExpression('/name="services\[\]" value="' . $server . '"/', $body);

        $group = $this->db->insert('nx_customer_groups', ['name' => 'Read only', 'discount_bp' => 0, 'can_order' => 1, 'can_manage_services' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->db->update('nx_users', ['customer_group_id' => $group], ['id' => $owner->id]);
        foreach ([$owner, $manager] as $viewer) {
            $this->actingAs($viewer);
            foreach (['/services', '/dashboard'] as $path) {
                $body = $this->get($path)->body();
                self::assertStringContainsString('data-service-card="' . $server . '"', $body, 'Still listed.');
                self::assertStringNotContainsString('href="/services/' . $server . '/console"', $body, 'The server refuses the console, so no link to it.');
                self::assertDoesNotMatchRegularExpression('/name="services\[\]" value="' . $server . '"/', $body, 'No bulk action the server would refuse.');
            }
        }
    }

    public function testTheDashboardShowsTheFirstCardsAndTheSharedOnes(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        for ($i = 1; $i <= 7; $i++) {
            $this->service($member, ['name' => 'Own ' . $i]);
        }
        $this->service($member, ['name' => 'Ended', 'status' => 'terminated']);
        $shared = $this->service($owner, ['name' => 'Shared server']);
        $sharedEnded = $this->service($owner, ['name' => 'Shared and gone', 'status' => 'terminated']);
        $this->member($owner, $member, ['services.view'], [$shared, $sharedEnded]);
        $this->actingAs($member);

        $body = $this->get('/dashboard')->body();
        preg_match_all('/data-service-card="(\d+)"/', $body, $m);
        self::assertCount(6, $m[1], 'At most six cards on the dashboard.');
        self::assertStringContainsString('Show all 8 services', $body, 'Own and shared, ended ones left out.');
        self::assertStringNotContainsString('Ended', $body);
        self::assertStringNotContainsString('Shared and gone', $body, 'Ended shared services are left out like the own ones.');

        $this->actingAs($this->createUser());
        self::assertStringContainsString('Order your first service', $this->get('/dashboard')->body(), 'Empty state.');
    }

    public function testCustomersWithoutServicesSeeTheEmptyState(): void
    {
        $this->actingAs($this->createUser());
        $body = $this->get('/services')->body();
        self::assertStringContainsString('You have no services yet.', $body);
        self::assertStringContainsString('class="nx-empty"', $body, 'Shared empty-state design.');
        self::assertStringContainsString('href="/store">Order your first service</a>', $body);
        self::assertStringNotContainsString('data-view-toggle', $body);
        self::assertStringNotContainsString('dash-chips', $body, 'No filters without services.');
    }

    public function testTheListFiltersByCategoryAndStatusWithCountedChips(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        $integration = $this->app->container()->get(IntegrationRepository::class)->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'a@pve!b', 'verify_tls' => true], ['token_secret' => 'x']);
        $vps = $this->service($owner, ['name' => 'VPS M', 'integration_id' => $integration, 'config' => ['node' => 'pve1']], ['node' => 'pve1', 'vmid' => 100, 'type' => 'qemu', 'step' => 'done']);
        $this->service($owner, ['name' => 'VPS S', 'status' => 'suspended']);
        $this->service($owner, ['category' => 'minecraft', 'name' => 'Craft', 'status' => 'provisioning']);
        $this->service($owner, ['category' => 'domain', 'name' => 'beispiel.de', 'status' => 'terminated']);
        $this->service($owner, ['category' => 'lxc', 'name' => 'Container', 'status' => 'cancelled'], []);
        $shared = $this->service($member, ['category' => 'teamspeak', 'name' => 'Voice']);
        $this->member($member, $owner, ['services.view'], [$shared]);
        $this->actingAs($owner);

        $body = $this->get('/services')->body();
        self::assertStringContainsString('<nav class="ui-crumbs"', $body, 'Breadcrumbs.');
        self::assertStringContainsString('<h1 class="ui-page-title">My services</h1>', $body);
        self::assertStringContainsString('5 services', $body, 'Own and shared services (cancelled ones are not loaded).');
        self::assertStringContainsString('class="ui-table table dash-table"', $body);
        self::assertStringContainsString('<a href="/services" aria-current="page">All <span class="ui-tabs__count">5</span></a>', $body);
        self::assertStringContainsString('<a href="/services?status=active">Active <span class="ui-tabs__count">2</span></a>', $body);
        self::assertStringContainsString('<a href="/services?status=suspended">Suspended <span class="ui-tabs__count">1</span></a>', $body);
        self::assertStringContainsString('<a href="/services?status=pending">Pending <span class="ui-tabs__count">1</span></a>', $body);
        self::assertStringContainsString('<a href="/services?status=cancelled">Ended <span class="ui-tabs__count">1</span></a>', $body);
        self::assertStringContainsString('<option value="vps">VPS / KVM (2)</option>', $body);
        self::assertStringContainsString('<option value="teamspeak">TeamSpeak servers (1)</option>', $body);
        self::assertStringNotContainsString('<option value="webhosting"', $body, 'Only categories with services.');
        self::assertStringContainsString('data-bulk-collapse', $body);
        self::assertStringNotContainsString('is-collapsed', $body, 'Without JavaScript the bulk actions stay visible.');

        $body = $this->get('/services?status=suspended')->body();
        self::assertStringContainsString('VPS S', $body);
        self::assertStringNotContainsString('VPS M', $body);
        self::assertStringNotContainsString('data-service-card="' . $shared . '"', $body);
        self::assertStringContainsString('<a href="/services?status=suspended" aria-current="page">', $body);
        self::assertStringContainsString('<input type="hidden" name="status" value="suspended">', $body, 'The search keeps the status.');
        self::assertStringContainsString('href="/services">Reset filter</a>', $body);

        $body = $this->get('/services?category=vps&status=pending')->body();
        self::assertStringNotContainsString('data-service-card=', $body);
        self::assertStringContainsString('No services match your search.', $body);
        self::assertStringContainsString('<a href="/services?category=vps">All <span class="ui-tabs__count">2</span></a>', $body, 'The chips count within the category.');
        self::assertStringContainsString('<a href="/services?category=vps&amp;status=pending" aria-current="page">Pending <span class="ui-tabs__count">0</span></a>', $body, 'The selected status stays visible.');

        $body = $this->get('/services?category=teamspeak')->body();
        self::assertStringContainsString('data-service-card="' . $shared . '"', $body);
        self::assertStringNotContainsString('data-service-card="' . $vps . '"', $body);
        self::assertStringContainsString('<option value="teamspeak" selected>', $body);

        self::assertStringContainsString('data-service-card="' . $vps . '"', $this->get('/services?category=nope&status=nope')->body(), 'Unknown filter values are ignored.');
    }

    public function testOperatingSystemDetection(): void
    {
        self::assertSame('debian', OsLogo::detect(['local:vztmpl/debian-12-standard_12.7-1_amd64.tar.zst']));
        self::assertSame('ubuntu', OsLogo::detect([null, '', 'Ubuntu 24.04 LTS']));
        self::assertSame('rocky', OsLogo::detect(['Rocky Linux 9']));
        self::assertSame('alma', OsLogo::detect(['AlmaLinux 9']));
        self::assertSame('windows', OsLogo::detect(['Windows Server 2022']));
        self::assertSame('windows', OsLogo::detect(['win2019-template']));
        self::assertSame('arch', OsLogo::detect(['local:vztmpl/archlinux-base_20240911-1_amd64.tar.zst']));
        self::assertSame('opensuse', OsLogo::detect(['openSUSE Leap 15.6']));
        self::assertSame(OsLogo::GENERIC, OsLogo::detect(['9000', 'aarch64 image', 'darwin']));
        self::assertSame(OsLogo::GENERIC, OsLogo::detect([]));
    }
}
