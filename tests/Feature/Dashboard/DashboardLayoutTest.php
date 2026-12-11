<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use Nebrix\Dashboard\DashboardLayout;
use Nebrix\Security\RateLimiter;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Customizable dashboard: widgets shown/hidden and ordered per user,
 * stored server-side, with a no-JavaScript fallback for moving widgets.
 */
final class DashboardLayoutTest extends FeatureTestCase
{
    use DashboardHelpers;

    /** @return list<string> widget IDs in the order they are rendered */
    private function rendered(string $body): array
    {
        preg_match_all('/data-widget="([a-z]+)"/', $body, $matches);

        return $matches[1];
    }

    public function testDefaultLayoutShowsEveryOfferedWidget(): void
    {
        $this->actingAs($this->createUser());
        $body = $this->get('/dashboard')->body();

        self::assertSame(['kpis', 'actions', 'categories', 'services', 'finance', 'activity', 'tickets', 'status'], $this->rendered($body), 'Discord is not configured: no community widget; no order: no onboarding.');
        self::assertStringContainsString('id="support-pin"', $body);
        self::assertStringContainsString('All invoices are paid.', $body);
        self::assertStringContainsString('All systems operational', $body);
        self::assertStringContainsString('action="/dashboard/layout"', $body);
        self::assertMatchesRegularExpression('#<script src="/assets/js/dashboard/layout\.js\?v=[0-9a-f]+" defer></script>#', $body);
        self::assertNoInlineCode($body);
    }

    public function testOrderAndVisibilityAreStoredPerUser(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $this->actingAs($user);

        $response = $this->post('/dashboard/layout', [
            'order' => ['status', 'services', 'finance', 'tickets', 'unknown'],
            'visible' => ['status', 'services', 'tickets', 'unknown'],
        ]);
        $this->assertRedirect($response, '/dashboard');
        $body = $this->get('/dashboard')->body();
        self::assertSame(['kpis', 'actions', 'categories', 'status', 'services', 'activity', 'tickets'], $this->rendered($body), 'Finances hidden, new order; widgets missing in the form keep their default place.');
        self::assertStringContainsString('Your dashboard has been saved.', $body);
        self::assertStringContainsString('name="visible[]" value="finance">', $body, 'Hidden widgets stay in the customize list (unchecked).');
        $stored = json_decode((string) $this->db->fetchValue('SELECT layout FROM nx_dashboard_preferences WHERE user_id = ?', [$user->id]), true);
        self::assertSame(['finance'], $stored['hidden']);
        self::assertNotContains('unknown', $stored['order'], 'Unknown widgets are dropped.');

        $this->actingAs($other);
        self::assertSame(['kpis', 'actions', 'categories', 'services', 'finance', 'activity', 'tickets', 'status'], $this->rendered($this->get('/dashboard')->body()), 'Other users keep their layout.');

        // Reset.
        $this->actingAs($user);
        $this->assertRedirect($this->post('/dashboard/layout/reset'), '/dashboard');
        self::assertNull($this->db->fetchValue('SELECT layout FROM nx_dashboard_preferences WHERE user_id = ?', [$user->id]));
        self::assertSame(['kpis', 'actions', 'categories', 'services', 'finance', 'activity', 'tickets', 'status'], $this->rendered($this->get('/dashboard')->body()));
    }

    public function testMovingWithoutJavaScriptAndHidingEverything(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        $order = ['kpis', 'actions', 'categories', 'services', 'finance', 'activity', 'tickets', 'status'];

        $this->assertRedirect($this->post('/dashboard/layout', ['order' => $order, 'visible' => $order, 'move' => 'tickets:up']), '/dashboard?customize=1#customize');
        self::assertSame(['kpis', 'actions', 'categories', 'services', 'finance', 'tickets', 'activity', 'status'], $this->rendered($this->get('/dashboard')->body()));
        $page = $this->get('/dashboard', ['customize' => '1'])->body();
        self::assertStringContainsString('class="p-card dash-customize" id="customize"', $page, 'The panel stays open.');

        $this->post('/dashboard/layout', ['order' => $order, 'visible' => $order, 'move' => 'kpis:up']);
        self::assertSame($order, $this->rendered($this->get('/dashboard')->body()), 'The first widget cannot move up.');

        $this->post('/dashboard/layout', ['order' => $order, 'visible' => 'status']);
        $body = $this->get('/dashboard')->body();
        self::assertSame([], $this->rendered($body), 'Invalid input hides nothing it cannot read – here: all hidden.');
        self::assertStringContainsString('All widgets are hidden.', $body);
        self::assertStringContainsString('class="ui-card dash-welcome"', $body, 'The welcome strip always stays.');
    }

    public function testWidgetsThatAreNotOfferedKeepTheirState(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        $settings = $this->app->container()->get(SettingsRepository::class);
        $order = ['services', 'finance', 'tickets', 'status'];
        $this->post('/dashboard/layout', ['order' => $order, 'visible' => ['services', 'finance', 'status']]);

        $settings->set('system.tickets_enabled', false);
        $body = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('value="tickets"', $body, 'Tickets switched off: not offered.');
        $this->post('/dashboard/layout', ['order' => ['services', 'finance', 'status'], 'visible' => ['services', 'finance', 'status', 'tickets']]);

        $settings->set('system.tickets_enabled', true);
        self::assertNotContains('tickets', $this->rendered($this->get('/dashboard')->body()), 'Still hidden as chosen before.');
    }

    public function testNewWidgetsAppearAtTheirDefaultPosition(): void
    {
        $user = $this->createUser();
        $this->db->insert('nx_dashboard_preferences', ['user_id' => $user->id, 'layout' => json_encode(['order' => ['news', 'services', 'figures'], 'hidden' => []]), 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $layout = $this->app->container()->get(DashboardLayout::class);

        $ids = array_column($layout->forUser($user->id, array_keys(DashboardLayout::WIDGETS)), 'id');
        self::assertSame(['onboarding', 'kpis', 'actions', 'categories', 'status', 'community', 'whatsapp', 'services', 'finance', 'activity', 'tickets'], $ids, 'Missing widgets after the previous one of the default order; news became the status widget, the key figures widget is dropped.');
        self::assertSame(['b', 'a', 'c'], DashboardLayout::move(['a', 'b', 'c'], 'b', 'up'));
        self::assertSame(['a', 'b', 'c'], DashboardLayout::move(['a', 'b', 'c'], 'c', 'down'));

        $this->db->update('nx_dashboard_preferences', ['layout' => 'not json'], ['user_id' => $user->id]);
        self::assertCount(11, $layout->forUser($user->id, array_keys(DashboardLayout::WIDGETS)), 'Broken data: default layout.');
    }

    public function testWidgetsOfEarlierVersionsMapOntoTheirSuccessors(): void
    {
        // Open invoices, upcoming payments and credit balance became the finance card; the key figures widget is gone.
        self::assertSame(['order' => ['finance', 'services', 'status'], 'hidden' => []], DashboardLayout::aliased(['order' => ['invoices', 'services', 'payments', 'figures', 'credit', 'news'], 'hidden' => ['invoices', 'figures']]), 'Visible while one predecessor was visible.');
        self::assertSame(['order' => ['services', 'finance'], 'hidden' => ['finance']], DashboardLayout::aliased(['order' => ['services', 'invoices', 'payments', 'credit'], 'hidden' => ['invoices', 'payments', 'credit']]), 'Hidden when every predecessor was hidden.');
        self::assertSame(['order' => ['services', 'finance'], 'hidden' => ['status']], DashboardLayout::aliased(['order' => ['services', 'finance'], 'hidden' => ['news', 'figures']]));

        $user = $this->createUser();
        $this->db->insert('nx_dashboard_preferences', ['user_id' => $user->id, 'layout' => json_encode(['order' => ['payments', 'services', 'news'], 'hidden' => ['news']]), 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->actingAs($user);
        self::assertSame(['kpis', 'actions', 'categories', 'finance', 'activity', 'tickets', 'services'], $this->rendered($this->get('/dashboard')->body()), 'Finances where the payments were; activity and tickets follow their default predecessor.');
    }

    public function testProtection(): void
    {
        self::assertSame(401, $this->post('/dashboard/layout', ['order' => ['status']])->status(), 'Guests.');

        $user = $this->createUser();
        $this->actingAs($user);
        self::assertSame(419, $this->post('/dashboard/layout', ['order' => ['status'], 'visible' => []], false)->status());
        self::assertNull($this->db->fetchValue('SELECT layout FROM nx_dashboard_preferences WHERE user_id = ?', [$user->id]));

        $limiter = $this->app->container()->get(RateLimiter::class);
        for ($i = 0; $i < 60; $i++) {
            $limiter->hit('dash-layout:' . $user->id, 600);
        }
        $this->post('/dashboard/layout', ['order' => ['status'], 'visible' => []]);
        self::assertNull($this->db->fetchValue('SELECT layout FROM nx_dashboard_preferences WHERE user_id = ?', [$user->id]));
        self::assertStringContainsString('Too many changes.', $this->get('/dashboard')->body());
    }
}
