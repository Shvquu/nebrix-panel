<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use Nebrix\Repository\CustomerGroupRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Quick actions of the dashboard: only what the shop offers and the
 * customer's group may order, plus ticket and credit top-up when enabled.
 */
final class QuickActionsTest extends FeatureTestCase
{
    use DashboardHelpers;

    private function product(string $category, ?int $groupId = null): void
    {
        $this->app->container()->get(ProductRepository::class)->create([
            'category' => $category, 'name' => ucfirst($category) . ' ' . bin2hex(random_bytes(2)), 'slug' => $category . '-' . bin2hex(random_bytes(3)), 'price' => 500, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => [], 'customer_group_id' => $groupId,
        ]);
    }

    /** @return list<string> */
    private function actions(string $body): array
    {
        preg_match_all('#<a class="ui-card dash-action" href="([^"]+)" data-action="([a-z]+)">#', $body, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $m): string => $m[2] . ' ' . $m[1], $matches);
    }

    public function testActionsFollowTheCatalogAndTheSettings(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('payments.credit.enabled', true);
        $user = $this->createUser();
        $this->actingAs($user);
        self::assertSame(['ticket /tickets/create', 'credit /invoices#top-up'], $this->actions($this->get('/dashboard')->body()), 'Nothing to order yet.');

        $this->product('lxc');
        $this->product('webhosting');
        $this->product('domain');
        $body = $this->get('/dashboard')->body();
        self::assertSame(['server /store?group=server', 'webhosting /store?category=webhosting', 'domain /store?category=domain', 'ticket /tickets/create', 'credit /invoices#top-up'], $this->actions($body));
        self::assertStringContainsString('data-widget="actions"', $body);
        self::assertNoInlineCode($body);

        $settings->set('system.tickets_enabled', false);
        $settings->set('payments.credit.enabled', false);
        self::assertSame(['server /store?group=server', 'webhosting /store?category=webhosting', 'domain /store?category=domain'], $this->actions($this->get('/dashboard')->body()));
    }

    public function testGroupsThatMayNotOrderGetNoOrderActions(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('payments.credit.enabled', false);
        $groups = $this->app->container()->get(CustomerGroupRepository::class);
        $blocked = $groups->save(null, ['name' => 'Blocked', 'description' => null, 'discount_bp' => 0, 'can_order' => false, 'can_manage_services' => true]);
        $this->product('vps');
        $this->product('webhosting', $blocked);
        $user = $this->createUser(attributes: ['customer_group_id' => $blocked]);
        $this->actingAs($user);
        self::assertSame(['ticket /tickets/create'], $this->actions($this->get('/dashboard')->body()));

        $this->app->container()->get(SettingsRepository::class)->set('system.tickets_enabled', false);
        $body = $this->get('/dashboard')->body();
        self::assertSame([], $this->actions($body));
        self::assertStringContainsString('No quick actions are available for your account.', $body, 'Intentional empty state.');
    }
}
