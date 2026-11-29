<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Controller\Shell\SearchController;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * Command palette search: every group is scoped on the server – customers
 * never see other accounts' objects, team members only what was shared,
 * staff only the groups their permissions allow.
 */
final class CommandPaletteTest extends FeatureTestCase
{
    use ShellTestHelpers;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:00:00'));
        $this->alice = $this->createUser(attributes: ['first_name' => 'Alice', 'last_name' => 'Zephyr', 'company' => 'Zephyr Hosting GmbH']);
        $this->bob = $this->createUser(attributes: ['first_name' => 'Bob', 'last_name' => 'Quill']);
    }

    public function testCustomersFindOnlyTheirOwnObjects(): void
    {
        $service = $this->makeService($this->alice, 'zeta-web-01');
        $this->makeService($this->alice, 'zeta-shop.de', 'domain');
        $invoice = $this->makeInvoice($this->alice, 'RE-ZETA-0001');
        $ticket = $this->makeTicket($this->alice, 'Zeta mail delivery problem');
        $order = $this->makeOrder($this->alice, 'ORD-ZETA-0001');
        $this->makeInvoice($this->alice, 'RE-ZETA-0002', 'paid', $order);
        // Bob's objects match the same words.
        $this->makeService($this->bob, 'zeta-backup');
        $this->makeService($this->bob, 'zeta-bob.de', 'domain');
        $this->makeInvoice($this->bob, 'RE-ZETA-0099');
        $this->makeTicket($this->bob, 'Zeta question from Bob');
        $this->makeOrder($this->bob, 'ORD-ZETA-0099');

        $this->actingAs($this->alice);
        $data = $this->searchJson('/search', 'zeta');
        $titles = self::titles($data);
        self::assertSame(['zeta-web-01'], $titles['services']);
        self::assertSame(['zeta-shop.de'], $titles['domains']);
        self::assertSame(['RE-ZETA-0002', 'RE-ZETA-0001'], $titles['invoices']);
        self::assertSame(['Zeta mail delivery problem'], $titles['tickets']);
        self::assertSame(['ORD-ZETA-0001'], $titles['orders']);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        foreach (['zeta-backup', 'zeta-bob.de', 'RE-ZETA-0099', 'from Bob', 'ORD-ZETA-0099'] as $foreign) {
            self::assertStringNotContainsString($foreign, $json);
        }

        // Links lead to the customer pages; an order links to its invoice.
        $hrefs = array_merge(...array_map(static fn (array $g): array => array_column($g['items'], 'href'), $data['groups']));
        self::assertContains('/services/' . $service, $hrefs);
        self::assertContains('/invoices/' . $invoice, $hrefs);
        self::assertContains('/tickets/' . $ticket, $hrefs);
        self::assertSame('/invoices/' . ($invoice + 1), $data['groups'][4]['items'][0]['href']);

        // Searching for Bob's invoice number finds nothing.
        self::assertSame([], $this->searchJson('/search', 'RE-ZETA-0099')['groups']);
    }

    public function testHostNamesAndAddressesAreSearched(): void
    {
        $service = $this->makeService($this->alice, 'My server', 'vps', 'active', ['_options' => ['hostname' => 'node7.zephyr.example']]);
        $now = $this->clock()->nowString();
        $pool = $this->db->insert('nx_ip_pools', ['name' => 'Pool', 'network' => '203.0.113.0/24', 'gateway' => '203.0.113.1', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_ip_addresses', ['pool_id' => $pool, 'address' => '203.0.113.77', 'status' => 'assigned', 'service_id' => $service, 'updated_at' => $now]);

        $this->actingAs($this->alice);
        self::assertSame(['My server'], self::titles($this->searchJson('/search', 'node7'))['services'] ?? []);
        self::assertSame(['My server'], self::titles($this->searchJson('/search', '203.0.113.77'))['services'] ?? []);

        $this->actingAs($this->bob);
        self::assertSame([], $this->searchJson('/search', '203.0.113.77')['groups']);

        // Staff: prefix search over host name and address.
        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        self::assertSame(['My server'], self::titles($this->searchJson('/admin/search', 'node7.zeph'))['services'] ?? []);
        self::assertSame(['My server'], self::titles($this->searchJson('/admin/search', '203.0.113.7'))['services'] ?? []);
    }

    public function testTeamMembersFindOnlySharedServicesAndInvoices(): void
    {
        $shared = $this->makeService($this->alice, 'zeta-shared');
        $this->makeService($this->alice, 'zeta-private');
        $this->makeInvoice($this->alice, 'RE-ZETA-0500');
        $this->makeTicket($this->alice, 'Zeta owner ticket');
        $this->shareAccount($this->alice, $this->bob, ['services.view'], [$shared]);

        $this->actingAs($this->bob);
        $titles = self::titles($this->searchJson('/search', 'zeta'));
        self::assertSame(['zeta-shared'], $titles['services']);
        self::assertArrayNotHasKey('invoices', $titles, 'No billing permission.');
        self::assertArrayNotHasKey('tickets', $titles, 'Tickets are never shared.');

        // With billing access the owner's invoices are found; a revoked membership ends access.
        $this->db->run("UPDATE nx_account_members SET permissions = 'services.view,billing' WHERE owner_id = ?", [$this->alice->id]);
        self::assertSame(['RE-ZETA-0500'], self::titles($this->searchJson('/search', 'zeta'))['invoices'] ?? []);
        $this->db->run("UPDATE nx_account_members SET status = 'revoked' WHERE owner_id = ?", [$this->alice->id]);
        self::assertSame([], $this->searchJson('/search', 'zeta')['groups']);
    }

    public function testRestartCommandListsOnlyServersTheUserMayManage(): void
    {
        $own = $this->makeService($this->alice, 'alpha-vps');
        $this->makeService($this->alice, 'alpha-web', 'webhosting');
        $this->makeService($this->alice, 'alpha-old', 'vps', 'suspended');
        $viewOnly = $this->makeService($this->bob, 'bob-view');
        $manage = $this->makeService($this->bob, 'bob-manage', 'dedicated');
        $this->shareAccount($this->bob, $this->alice, ['services.view'], [$viewOnly]);
        $carol = $this->createUser();
        $carolServer = $this->makeService($carol, 'carol-manage', 'minecraft');
        $this->shareAccount($carol, $this->alice, ['services.view', 'services.manage'], [$carolServer]);

        $this->actingAs($this->alice);
        $data = $this->searchJson('/search', '', ['pick' => 'servers']);
        self::assertSame('servers', $data['groups'][0]['key']);
        $items = $data['groups'][0]['items'];
        self::assertSame(['alpha-vps', 'carol-manage'], array_column($items, 'title'));
        self::assertSame('/services/' . $own . '#service-actions', $items[0]['href']);
        self::assertSame(['carol-manage'], array_column($this->searchJson('/search', 'carol', ['pick' => 'servers'])['groups'][0]['items'], 'title'));
        self::assertNotContains('bob-manage', array_column($items, 'title'));
        unset($manage);
    }

    public function testStaffSeeOnlyGroupsTheirPermissionsAllow(): void
    {
        $this->makeService($this->alice, 'zephyr-node');
        $this->makeInvoice($this->alice, 'ZEPH-2026-1');
        $this->makeTicket($this->alice, 'Zephyr cannot log in');
        $this->makeOrder($this->alice, 'ZEPH-ORD-1');

        // Support staff with tickets only: no customer, service or invoice group.
        $this->actingAs($this->staffWith(['tickets.view']));
        $titles = self::titles($this->searchJson('/admin/search', 'zeph'));
        self::assertSame(['tickets'], array_keys($titles));
        self::assertSame(['Zephyr cannot log in'], $titles['tickets']);

        // Customers group by last name, company, e-mail prefix and customer number; staff accounts are not listed.
        $this->createUser(Role::SUPPORT, ['first_name' => 'Zeph', 'last_name' => 'Staffer']);
        $this->actingAs($this->staffWith(['customers.view']));
        $titles = self::titles($this->searchJson('/admin/search', 'zeph'));
        self::assertSame(['customers'], array_keys($titles));
        self::assertSame(['Zephyr Hosting GmbH (Alice Zephyr)'], $titles['customers']);
        self::assertSame(['Zephyr Hosting GmbH (Alice Zephyr)'], self::titles($this->searchJson('/admin/search', 'alice zep'))['customers'] ?? []);
        self::assertSame(['Zephyr Hosting GmbH (Alice Zephyr)'], self::titles($this->searchJson('/admin/search', '#' . $this->alice->id))['customers'] ?? []);
        self::assertSame(['Bob Quill'], self::titles($this->searchJson('/admin/search', substr($this->bob->email, 0, 12)))['customers'] ?? []);
        // Prefix search: a word in the middle of a name does not match.
        self::assertSame([], $this->searchJson('/admin/search', 'ephyr')['groups']);

        // A super administrator sees every group.
        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        $titles = self::titles($this->searchJson('/admin/search', 'zeph'));
        foreach (['customers', 'services', 'invoices', 'orders', 'tickets'] as $key) {
            self::assertArrayHasKey($key, $titles);
        }
    }

    public function testEndpointsAreRestrictedToTheirArea(): void
    {
        self::assertTrue($this->get('/search', ['q' => 'zeta'])->isRedirect(), 'Guests are sent to the sign-in.');
        $this->actingAs($this->alice);
        self::assertSame(403, $this->get('/admin/search', ['q' => 'zeta'])->status());
        self::assertSame(405, $this->post('/search', ['q' => 'zeta'])->status());
    }

    public function testShortQueriesAreNotSearchedAndSearchesAreRateLimited(): void
    {
        $this->makeService($this->alice, 'z1');
        $this->actingAs($this->alice);
        self::assertSame([], $this->searchJson('/search', 'z')['groups']);
        self::assertSame([], $this->searchJson('/search', ' ')['groups']);

        for ($i = 3; $i < SearchController::PER_MINUTE; $i++) { // two searches above, one below
            $this->get('/search', ['q' => 'z1']);
        }
        self::assertSame(200, $this->get('/search', ['q' => 'z1'])->status());
        $limited = $this->get('/search', ['q' => 'z1']);
        self::assertSame(429, $limited->status());
        self::assertNotNull($limited->header('Retry-After'));
        self::assertSame([], json_decode($limited->body(), true)['groups']);

        // Other users are not affected.
        $this->actingAs($this->bob);
        self::assertSame(200, $this->get('/search', ['q' => 'z1'])->status());
    }

    public function testResultsArePlainTextJson(): void
    {
        $this->makeService($this->alice, '<img src=x onerror=alert(1)> zeta');
        $this->actingAs($this->alice);
        $response = $this->get('/search', ['q' => 'zeta']);
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $response->header('Cache-Control'));
        $data = json_decode($response->body(), true);
        // The raw text is returned; the palette renders it with textContent.
        self::assertSame('<img src=x onerror=alert(1)> zeta', $data['groups'][0]['items'][0]['title']);
    }

    public function testLayoutsRenderThePaletteWithPermittedCommands(): void
    {
        $this->actingAs($this->alice);
        $page = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-palette', $page);
        self::assertStringContainsString('data-endpoint="/search"', $page);
        self::assertStringContainsString('js/shell/palette.js', $page);
        self::assertStringContainsString('Restart server', html_entity_decode($page));

        $this->actingAs($this->staffWith(['tickets.view']));
        $admin = html_entity_decode($this->get('/admin/tickets')->body());
        self::assertStringContainsString('data-endpoint="/admin/search"', $admin);
        self::assertStringNotContainsString('Create customer', $admin);
        self::assertStringNotContainsString('Search all customers', $admin);
        self::assertStringContainsString('data-palette-open', $admin, 'Search button without the customer search field.');

        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        $admin = html_entity_decode($this->get('/admin')->body());
        self::assertStringContainsString('Create customer', $admin);
        self::assertStringContainsString('data-palette-trigger', $admin);
    }
}
