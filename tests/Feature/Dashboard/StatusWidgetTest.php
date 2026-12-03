<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Compact system status widget of the dashboard: overall state, one line
 * per component group, the next maintenance and the latest blog posts.
 */
final class StatusWidgetTest extends FeatureTestCase
{
    use DashboardHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
    }

    public function testGroupsMaintenanceAndNews(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('blog.enabled', false);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-widget="status"', $body);
        self::assertStringNotContainsString('data-widget="news"', $body);
        self::assertStringContainsString('All systems operational', $body);
        self::assertStringNotContainsString('dash-sysstatus__groups', $body, 'No components: no list.');

        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/status/components', ['name' => 'Cloud servers FSN', 'group_name' => 'Servers', 'status' => 'operational', 'is_visible' => '1', 'sort_order' => '1']);
        $this->post('/admin/status/components', ['name' => 'Cloud servers NBG', 'group_name' => 'Servers', 'status' => 'degraded', 'is_visible' => '1', 'sort_order' => '2']);
        $this->post('/admin/status/components', ['name' => 'Customer area', 'group_name' => 'Panel', 'status' => 'operational', 'is_visible' => '1']);
        $this->post('/admin/status/components', ['name' => 'Internal', 'status' => 'major_outage']);
        $this->post('/admin/status/incidents', [
            'type' => 'maintenance', 'title' => 'Switch <b>upgrade</b>', 'impact' => 'none', 'status' => 'scheduled',
            'starts_at' => '2026-12-05T02:00', 'ends_at' => '2026-12-05T04:00', 'component_ids' => [], 'message' => 'Short interruptions.', 'is_published' => '1',
        ]);

        $this->actingAs($customer);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('Some systems are degraded', $body);
        self::assertMatchesRegularExpression('#<li class="dash-sysstatus__group" data-state="degraded">.*?Servers</span>\s*<span class="dash-sysstatus__count small muted">1 of 2 operational</span>#s', $body);
        self::assertMatchesRegularExpression('#<li class="dash-sysstatus__group" data-state="operational">.*?Panel</span>\s*<span class="dash-sysstatus__count small muted">Operational</span>#s', $body);
        self::assertStringNotContainsString('Internal', $body, 'Hidden components stay internal.');
        self::assertStringContainsString('Planned maintenance', $body);
        self::assertStringContainsString('Switch &lt;b&gt;upgrade&lt;/b&gt;', $body);
        self::assertStringContainsString('href="/status"', $body);
        self::assertNoInlineCode($body);
    }
}
