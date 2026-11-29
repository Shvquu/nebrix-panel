<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use Nebrix\Auth\User;
use Nebrix\Billing\CreditService;
use Nebrix\Core\Config;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Security\RateLimiter;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakeProxmox;

/**
 * Bulk start/stop/restart of services and bulk payment of invoices with
 * account credit: every item is checked on its own (ownership, team
 * permission, customer group, state, rate limits), partial success is
 * reported per item.
 */
final class BulkActionsTest extends FeatureTestCase
{
    use DashboardHelpers;

    private FakeHttp $http;

    private FakeProxmox $pve;

    private int $proxmoxId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
        $this->http = new FakeHttp();
        $this->pve = new FakeProxmox();
        $this->pve->register($this->http);
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->proxmoxId = $container->get(IntegrationRepository::class)->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0']);
    }

    private function server(User $owner, string $name, string $status = 'active'): int
    {
        $id = $this->service($owner, ['name' => $name, 'status' => $status, 'integration_id' => $this->proxmoxId, 'config' => ['node' => 'pve1']]);
        $this->app->container()->get(ServiceRepository::class)->mergeRemote($id, ['node' => 'pve1', 'vmid' => 20000 + $id, 'type' => 'qemu', 'step' => 'done']);
        $this->pve->addGuest(20000 + $id, 'qemu', $id);

        return $id;
    }

    /** @return list<string> power actions sent to Proxmox as "vmid:action" */
    private function powerCalls(): array
    {
        return array_map(static function ($request): string {
            preg_match('#/qemu/(\d+)/status/(\w+)$#', $request->getUri()->getPath(), $m);

            return $m[1] . ':' . $m[2];
        }, $this->http->requests('POST', '/api2/json/nodes/pve1/qemu/\d+/status/\w+'));
    }

    public function testServicesAreCheckedAndRunOneByOne(): void
    {
        $owner = $this->createUser();
        $a = $this->server($owner, 'Server A');
        $b = $this->server($owner, 'Server B');
        $suspended = $this->server($owner, 'Server C', 'suspended');
        $domain = $this->service($owner, ['category' => 'domain', 'name' => 'example.de']);
        $foreign = $this->server($this->createUser(), 'Foreign');
        $this->actingAs($owner);

        $list = $this->get('/services')->body();
        self::assertStringContainsString('name="services[]" value="' . $a . '" form="bulk-services"', $list);
        self::assertStringNotContainsString('name="services[]" value="' . $domain . '"', $list, 'Only services with power actions.');
        self::assertStringNotContainsString('name="services[]" value="' . $suspended . '"', $list);
        self::assertStringContainsString('action="/services/bulk"', $list);

        $response = $this->post('/services/bulk', ['action' => 'restart', 'services' => [(string) $a, (string) $b, (string) $suspended, (string) $domain, (string) $foreign, 'abc', (string) $a]]);
        $this->assertRedirect($response, '/services');
        self::assertSame([(20000 + $a) . ':reboot', (20000 + $b) . ':reboot'], $this->powerCalls(), 'Restart = reboot; each service once.');

        $page = $this->get('/services')->body();
        self::assertStringContainsString('The bulk action has been carried out only partly.', $page);
        self::assertStringContainsString('2 of 5 carried out', $page, 'Per-item result list.');
        self::assertStringContainsString('The action has been sent to the server.', $page);
        self::assertStringContainsString('This action is not available for the service.', $page);
        self::assertStringContainsString('Service not found or no permission to manage it.', $page);
        self::assertStringNotContainsString('Foreign', $page);
        self::assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.action'"), 'Audit log of the action runner.');
        self::assertStringNotContainsString('2 of 5 carried out', $this->get('/services')->body(), 'Results are shown once.');

        // "Stop" is the graceful shutdown, never the forced stop.
        $this->post('/services/bulk', ['action' => 'stop', 'services' => [(string) $a]]);
        self::assertSame((20000 + $a) . ':shutdown', $this->powerCalls()[2]);
        self::assertStringContainsString('The bulk action has been carried out for all selected items.', $this->get('/services')->body());

        // Only the offered bulk actions.
        $this->post('/services/bulk', ['action' => 'reinstall', 'services' => [(string) $a]]);
        self::assertCount(3, $this->powerCalls());
        self::assertStringContainsString('Choose one of the offered actions.', $this->get('/services')->body());
        $this->post('/services/bulk', ['action' => 'start', 'services' => []]);
        self::assertStringContainsString('Please select at least one service.', $this->get('/services')->body());
    }

    public function testPerServiceRateLimitAndRequestLimitAndCsrf(): void
    {
        $owner = $this->createUser();
        $a = $this->server($owner, 'Server A');
        $b = $this->server($owner, 'Server B');
        $this->actingAs($owner);
        $limiter = $this->app->container()->get(RateLimiter::class);
        for ($i = 0; $i < 10; $i++) {
            $limiter->hit('service-action:' . $a, 300);
        }

        self::assertSame(419, $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $a]], false)->status());
        $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $a, (string) $b]]);
        self::assertSame([(20000 + $b) . ':start'], $this->powerCalls(), 'The per-service limit of the service page applies.');
        self::assertStringContainsString('Too many actions for this service.', $this->get('/services')->body());

        for ($i = $limiter->attempts('dash-bulk-services:' . $owner->id); $i < 10; $i++) {
            $limiter->hit('dash-bulk-services:' . $owner->id, 300);
        }
        $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $b]]);
        self::assertCount(1, $this->powerCalls());
        self::assertStringContainsString('Too many bulk actions.', $this->get('/services')->body());
    }

    public function testTeamMembersAndCustomerGroups(): void
    {
        $owner = $this->createUser();
        $a = $this->server($owner, 'Server A');
        $viewer = $this->createUser();
        $manager = $this->createUser();
        $this->member($owner, $viewer, ['services.view']);
        $this->member($owner, $manager, ['services.view', 'services.manage']);

        $this->actingAs($viewer);
        self::assertStringNotContainsString('name="services[]"', $this->get('/services')->body(), 'No selection without the manage permission.');
        $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $a]]);
        self::assertSame([], $this->powerCalls());
        self::assertStringContainsString('Service not found or no permission to manage it.', $this->get('/services')->body());

        $this->actingAs($manager);
        self::assertStringContainsString('name="services[]" value="' . $a . '"', $this->get('/services')->body());
        $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $a]]);
        self::assertCount(1, $this->powerCalls());

        // The owner's customer group forbids managing services: members are bound as well.
        $group = $this->db->insert('nx_customer_groups', ['name' => 'Restricted', 'discount_bp' => 0, 'can_order' => 1, 'can_manage_services' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->db->update('nx_users', ['customer_group_id' => $group], ['id' => $owner->id]);
        $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $a]]);
        self::assertCount(1, $this->powerCalls());
        self::assertStringContainsString('Your customer group does not allow managing services.', $this->get('/services')->body());
        $this->actingAs($owner);
        $this->post('/services/bulk', ['action' => 'start', 'services' => [(string) $a]]);
        self::assertCount(1, $this->powerCalls());
    }

    private function invoice(User $user, int $total, string $due, string $status = 'unpaid', string $type = 'renewal'): int
    {
        return $this->db->insert('nx_invoices', [
            'number' => 'INV-' . bin2hex(random_bytes(4)), 'user_id' => $user->id, 'type' => $type, 'status' => $status, 'currency' => 'EUR',
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'due_at' => $due, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
    }

    public function testInvoicesArePaidWithCreditOneByOne(): void
    {
        $owner = $this->createUser();
        $credit = $this->app->container()->get(CreditService::class);
        $credit->adjust($owner->id, 1000, 'test');
        $a = $this->invoice($owner, 300, '2026-11-20 00:00:00');
        $b = $this->invoice($owner, 500, '2026-11-25 00:00:00');
        $c = $this->invoice($owner, 400, '2026-11-28 00:00:00');
        $paid = $this->invoice($owner, 100, '2026-11-01 00:00:00', 'paid');
        $topUp = $this->invoice($owner, 2000, '2026-11-02 00:00:00', 'unpaid', 'credit');
        $foreign = $this->invoice($this->createUser(), 50, '2026-11-01 00:00:00');
        $this->actingAs($owner);

        $page = $this->get('/invoices')->body();
        self::assertStringContainsString('name="invoices[]" value="' . $a . '" form="bulk-invoices" data-bulk-item data-amount="300"', $page);
        self::assertStringNotContainsString('name="invoices[]" value="' . $paid . '"', $page);
        self::assertStringNotContainsString('name="invoices[]" value="' . $topUp . '"', $page, 'Credit cannot buy credit.');

        $this->assertRedirect($this->post('/invoices/bulk-pay', ['invoices' => [(string) $c, (string) $b, (string) $a, (string) $paid, (string) $topUp, (string) $foreign]]), '/invoices');
        $status = fn (int $id): string => (string) $this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$id]);
        self::assertSame(['paid', 'paid', 'unpaid'], [$status($a), $status($b), $status($c)], 'Oldest due date first until the credit runs out.');
        self::assertSame('unpaid', $status($foreign));
        self::assertSame(200, $credit->balance($owner->id));
        self::assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_transactions WHERE gateway = 'credit' AND user_id = ?", [$owner->id]), 'Regular credit payments.');

        $page = $this->get('/invoices')->body();
        self::assertStringContainsString('2 of 6 carried out', $page);
        self::assertStringContainsString('Paid with account credit.', $page);
        self::assertStringContainsString('Your credit balance does not cover this invoice, or it cannot be paid with credit.', $page);
        self::assertStringContainsString('This invoice is already settled.', $page);
        self::assertStringContainsString('Invoice not found.', $page);

        // Paying again changes nothing.
        $this->post('/invoices/bulk-pay', ['invoices' => [(string) $a]]);
        self::assertSame(200, $credit->balance($owner->id));
    }

    public function testMembersCannotPaySharedInvoicesWithTheirCredit(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        $this->member($owner, $member, ['billing']);
        $credit = $this->app->container()->get(CreditService::class);
        $credit->adjust($member->id, 5000, 'test');
        $shared = $this->invoice($owner, 300, '2026-11-20 00:00:00');
        $this->actingAs($member);

        $page = $this->get('/invoices')->body();
        self::assertStringContainsString('Invoices of shared accounts', $page);
        self::assertStringNotContainsString('value="' . $shared . '" form="bulk-invoices"', $page);
        $this->post('/invoices/bulk-pay', ['invoices' => [(string) $shared]]);
        self::assertSame('unpaid', $this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$shared]));
        self::assertSame(5000, $credit->balance($member->id));
        self::assertStringContainsString('Invoice not found.', $this->get('/invoices')->body());
    }

    public function testInvoiceBulkPaymentLimitsAndSettings(): void
    {
        $owner = $this->createUser();
        $credit = $this->app->container()->get(CreditService::class);
        $credit->adjust($owner->id, 1000, 'test');
        $a = $this->invoice($owner, 300, '2026-11-20 00:00:00');
        $this->actingAs($owner);

        self::assertSame(419, $this->post('/invoices/bulk-pay', ['invoices' => [(string) $a]], false)->status());
        $this->post('/invoices/bulk-pay', ['invoices' => 'all']);
        self::assertStringContainsString('Please select at least one invoice.', $this->get('/invoices')->body());

        $limiter = $this->app->container()->get(RateLimiter::class);
        for ($i = $limiter->attempts('payment-start:' . $owner->id); $i < 20; $i++) {
            $limiter->hit('payment-start:' . $owner->id, 3600);
        }
        $this->post('/invoices/bulk-pay', ['invoices' => [(string) $a]]);
        self::assertSame('unpaid', $this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$a]));
        self::assertStringContainsString('Too many payment attempts.', $this->get('/invoices')->body());
        $limiter->clear('payment-start:' . $owner->id);

        $this->app->container()->get(SettingsRepository::class)->set('payments.credit.enabled', false);
        self::assertStringNotContainsString('action="/invoices/bulk-pay"', $this->get('/invoices')->body());
        $this->post('/invoices/bulk-pay', ['invoices' => [(string) $a]]);
        self::assertSame('unpaid', $this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$a]), 'Credit payments switched off.');
        self::assertSame(1000, $credit->balance($owner->id));
    }
}
