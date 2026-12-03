<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use Nebrix\Auth\User;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * KPI row of the dashboard: active services (own and shared), wallet
 * balance, open invoices and open tickets – real values only, the trend
 * only with spending history.
 */
final class KpiTest extends FeatureTestCase
{
    use DashboardHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
    }

    private function invoice(User $user, string $status, int $total, string $due, ?string $paid = null, string $type = 'renewal'): void
    {
        $this->db->insert('nx_invoices', [
            'number' => 'INV-' . bin2hex(random_bytes(4)), 'user_id' => $user->id, 'type' => $type, 'status' => $status, 'currency' => 'EUR',
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'due_at' => $due, 'paid_at' => $paid, 'created_at' => $due, 'updated_at' => $due,
        ]);
    }

    /** @return array<string, array{tone: string, value: string, hint: string}> */
    private function kpis(string $body): array
    {
        preg_match_all('#<a class="ui-kpi ui-card dash-kpi" href="[^"]+" data-tone="([a-z]+)" data-kpi="([a-z]+)">.*?<span class="dash-kpi__number"[^>]*>([^<]*)</span>.*?<span class="ui-kpi__hint">([^<]*)</span>#s', $body, $matches, PREG_SET_ORDER);
        $result = [];
        foreach ($matches as $m) {
            $result[$m[2]] = ['tone' => $m[1], 'value' => $m[3], 'hint' => html_entity_decode($m[4])];
        }

        return $result;
    }

    public function testKpisShowRealValuesOnly(): void
    {
        $user = $this->createUser();
        $owner = $this->createUser();
        $this->actingAs($user);
        $kpis = $this->kpis($this->get('/dashboard')->body());
        self::assertSame(['services', 'wallet', 'invoices', 'tickets'], array_keys($kpis));
        self::assertSame(['tone' => 'neutral', 'value' => '0', 'hint' => 'No active services yet.'], $kpis['services']);
        self::assertSame(['tone' => 'accent', 'value' => '€0.00', 'hint' => 'Renewals are paid from your credit.'], $kpis['wallet']);
        self::assertSame(['tone' => 'success', 'value' => '0', 'hint' => 'All invoices are paid.'], $kpis['invoices']);
        self::assertSame(['tone' => 'neutral', 'value' => '0', 'hint' => 'No open tickets.'], $kpis['tickets']);

        $this->service($user, ['name' => 'Own A']);
        $this->service($user, ['name' => 'Own B', 'status' => 'suspended']);
        $this->service($user, ['name' => 'Ended', 'status' => 'terminated']);
        $sharedId = $this->service($owner, ['name' => 'Shared']);
        $this->service($owner, ['name' => 'Not shared']);
        $this->member($owner, $user, ['services.view'], [$sharedId]);
        $this->db->update('nx_users', ['credit_balance' => 2550], ['id' => $user->id]);
        $this->invoice($user, 'unpaid', 1200, '2026-11-20 00:00:00');
        $this->invoice($user, 'unpaid', 300, '2026-12-10 00:00:00');
        $this->invoice($owner, 'unpaid', 9900, '2026-11-20 00:00:00');
        $now = $this->clock()->nowString();
        $this->db->insert('nx_tickets', ['user_id' => $user->id, 'subject' => 'A', 'status' => 'answered', 'priority' => 'normal', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_tickets', ['user_id' => $user->id, 'subject' => 'B', 'status' => 'open', 'priority' => 'normal', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_tickets', ['user_id' => $user->id, 'subject' => 'C', 'status' => 'closed', 'priority' => 'normal', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_tickets', ['user_id' => $owner->id, 'subject' => 'D', 'status' => 'open', 'priority' => 'normal', 'created_at' => $now, 'updated_at' => $now]);

        $body = $this->get('/dashboard')->body();
        $kpis = $this->kpis($body);
        self::assertSame(['tone' => 'warning', 'value' => '2', 'hint' => '1 suspended'], $kpis['services'], 'Own active + shared active; suspended as the contextual status.');
        self::assertSame(['tone' => 'accent', 'value' => '€25.50', 'hint' => 'Renewals are paid from your credit.'], $kpis['wallet']);
        self::assertSame(['tone' => 'danger', 'value' => '2', 'hint' => '€15.00 open · 1 overdue'], $kpis['invoices']);
        self::assertSame(['tone' => 'accent', 'value' => '2', 'hint' => '1 answered – your reply is pending'], $kpis['tickets']);
        self::assertStringContainsString('data-count-to="25.5" data-count-decimals="2">€25.50</span>', $body, 'Count-up with the final value in the markup.');
        self::assertStringNotContainsString('ui-kpi__trend', $body, 'No trend without history.');
        self::assertStringContainsString('href="/services?status=active"', $body);
        self::assertNoInlineCode($body);

        $this->db->update('nx_users', ['credit_balance' => -500, 'auto_pay_credit' => 0], ['id' => $user->id]);
        $kpis = $this->kpis($this->get('/dashboard')->body());
        self::assertSame(['tone' => 'danger', 'value' => '€-5.00', 'hint' => 'Your balance is negative.'], $kpis['wallet']);
    }

    public function testWalletTrendOnlyWithTwoMonthsOfSpending(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        $this->invoice($user, 'paid', 1000, '2026-11-05 10:00:00', '2026-11-05 10:00:00');
        self::assertStringNotContainsString('ui-kpi__trend', $this->get('/dashboard')->body(), 'One month is no history.');

        $this->invoice($user, 'paid', 1500, '2026-12-01 10:00:00', '2026-12-01 10:00:00');
        $this->invoice($user, 'paid', 4000, '2026-10-20 10:00:00', '2026-10-20 10:00:00');
        $this->invoice($user, 'paid', 777, '2026-11-20 10:00:00', '2026-11-20 10:00:00', 'credit');
        self::assertStringNotContainsString('ui-kpi__trend', $this->get('/dashboard')->body(), 'Two months, but the account has not been paying for the whole comparison period.');

        $this->invoice($user, 'paid', 900, '2026-09-10 10:00:00', '2026-09-10 10:00:00');
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('<span class="ui-kpi__trend" data-direction="down" data-neutral title="Spent in the last 30 days">', $body, 'Spending less is no success and more no error: neutral colour.');
        self::assertStringContainsString('Less than in the 30 days before:</span> €25.00', $body, 'Last 30 days: 10 + 15; the 30 days before: 40; top-ups are not spending.');
    }

    public function testTicketCardIsHiddenWhenTicketsAreOff(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('system.tickets_enabled', false);
        $this->actingAs($this->createUser());
        $body = $this->get('/dashboard')->body();
        self::assertSame(['services', 'wallet', 'invoices'], array_keys($this->kpis($body)));
        self::assertStringContainsString('data-count="3"', $body);
        self::assertStringNotContainsString('Open tickets', $body);
    }
}
