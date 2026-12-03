<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use Nebrix\Auth\User;
use Nebrix\Dashboard\DashboardWidgets;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Finance card of the dashboard: balance and automatic payments, monthly
 * costs, open invoices, next payments and latest transactions in one card
 * with tabs; the invoice alert on top only for overdue invoices.
 */
final class FinanceWidgetTest extends FeatureTestCase
{
    use DashboardHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
    }

    private function invoice(User $user, int $total, string $due, string $status = 'unpaid'): int
    {
        return $this->db->insert('nx_invoices', [
            'number' => 'INV-' . bin2hex(random_bytes(4)), 'user_id' => $user->id, 'type' => 'renewal', 'status' => $status, 'currency' => 'EUR',
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'due_at' => $due, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
    }

    public function testBalanceInvoicesAndTransactionsInOneCard(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('payments.credit.enabled', true);
        $user = $this->createUser();
        $this->db->update('nx_users', ['credit_balance' => 1250], ['id' => $user->id]);
        $this->service($user, ['name' => 'Server', 'recurring_amount' => 1000, 'tax_rate_bp' => 1900, 'next_due_at' => '2027-03-01 00:00:00']);
        $open = $this->invoice($user, 300, '2026-12-20 00:00:00');
        $paid = $this->invoice($user, 500, '2026-11-20 00:00:00', 'paid');
        $this->db->insert('nx_transactions', ['invoice_id' => $paid, 'user_id' => $user->id, 'gateway' => 'paypal', 'type' => 'payment', 'status' => 'completed', 'reference' => 'pp-1', 'amount' => 500, 'currency' => 'EUR', 'created_at' => '2026-11-20 10:00:00', 'updated_at' => '2026-11-20 10:00:00']);
        $this->db->insert('nx_transactions', ['invoice_id' => null, 'user_id' => $this->createUser()->id, 'gateway' => 'stripe', 'type' => 'payment', 'status' => 'completed', 'reference' => 'st-1', 'amount' => 777, 'currency' => 'EUR', 'created_at' => '2026-11-21 10:00:00', 'updated_at' => '2026-11-21 10:00:00']);
        $this->actingAs($user);

        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-widget="finance"', $body);
        self::assertStringNotContainsString('data-widget="invoices"', $body);
        self::assertStringContainsString('<strong class="dash-finance__amount">€12.50</strong>', $body);
        self::assertStringContainsString('€11.90 <span class="muted">incl. VAT</span>', $body, 'Monthly costs of the server.');
        self::assertStringContainsString('Renewals are paid automatically from your credit as long as it covers them.', $body);
        self::assertStringContainsString('id="finance-tab-invoices" aria-controls="finance-panel-invoices" aria-selected="true"', $body, 'Open invoices first.');
        self::assertStringContainsString('<span class="ui-tabs__count">1</span>', $body);
        self::assertStringContainsString('href="/invoices/' . $open . '"', $body);
        self::assertStringContainsString('Pay now', $body);
        self::assertStringContainsString('€5.00', $body, 'Latest transaction.');
        self::assertStringContainsString('Paypal', $body);
        self::assertStringNotContainsString('€7.77', $body, 'Transactions of other accounts.');
        self::assertStringNotContainsString('is overdue', $body, 'Not overdue: no alert.');
        self::assertStringNotContainsString('unpaid invoice(s)', $body);
        self::assertMatchesRegularExpression('#<script src="/assets/js/ui/tabs\.js\?v=[0-9a-f]+" defer></script>#', $body);
        self::assertNoInlineCode($body);

        // Overdue: the alert on top of the page, the total of the overdue invoices only.
        $this->invoice($user, 450, '2026-11-25 00:00:00');
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('1 invoice totalling €4.50 is overdue. Please pay it to keep your services running.', $body);
        self::assertStringContainsString('Overdue', $body);

        // An overdue invoice in another currency is counted but never added to the total of the shop currency.
        $foreign = $this->invoice($user, 9900, '2026-11-26 00:00:00');
        $this->db->update('nx_invoices', ['currency' => 'USD'], ['id' => $foreign]);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('2 invoices totalling €4.50 are overdue.', $body);
        self::assertStringNotContainsString('103.50', $body);

        // The transactions page keeps working with the extracted query.
        $page = $this->get('/transactions')->body();
        self::assertStringContainsString('€5.00', $page);
        self::assertStringNotContainsString('€7.77', $page);
    }

    public function testEmptyStatesAndTheUpcomingTab(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('payments.credit.enabled', false);
        $user = $this->createUser();
        $this->actingAs($user);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('All invoices are paid.', $body);
        self::assertStringContainsString('No payments due in the next 45 days.', $body);
        self::assertStringContainsString('No transactions yet.', $body);
        self::assertStringContainsString('Renewals are paid with your invoices.', $body, 'No credit payments: no setting to change.');
        preg_match('#<div class="dash-finance__balance">.*?</div>#s', $body, $balance);
        self::assertStringNotContainsString('Top up credit', $balance[0] ?? 'missing', 'No top-up button without prepaid credit.');

        // A renewal within the horizon but no open invoice: the upcoming tab is shown first.
        $this->service($user, ['name' => 'Server', 'next_due_at' => '2026-12-10 00:00:00']);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('id="finance-tab-upcoming" aria-controls="finance-panel-upcoming" aria-selected="true"', $body);
        self::assertStringContainsString('<div id="finance-panel-invoices" class="dash-finance__panel" role="tabpanel" aria-labelledby="finance-tab-invoices" tabindex="0" hidden>', $body);
        self::assertStringContainsString('Payment by you', $body);
        self::assertStringContainsString('aria-selected="true">Upcoming <span class="ui-tabs__count">1</span>', $body);

        // More renewals than rows: the badge says so instead of pretending the list is complete.
        for ($i = 1; $i <= DashboardWidgets::FINANCE_ROWS; $i++) {
            $this->service($user, ['name' => 'Server ' . $i, 'next_due_at' => '2026-12-1' . $i . ' 00:00:00']);
        }
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('<span class="ui-tabs__count">' . DashboardWidgets::FINANCE_ROWS . '+</span>', $body);
    }
}
