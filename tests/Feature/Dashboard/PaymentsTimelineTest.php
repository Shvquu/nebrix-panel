<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use Nebrix\Auth\User;
use Nebrix\Dashboard\SpendingChart;
use Nebrix\Dashboard\UpcomingPayments;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Upcoming payments widget (open invoices, estimated renewals, who pays
 * them) and the monthly spending chart of the invoice overview.
 */
final class PaymentsTimelineTest extends FeatureTestCase
{
    use DashboardHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
    }

    private function invoice(User $user, string $status, string $type, int $total, string $date, ?int $serviceId = null, string $currency = 'EUR'): int
    {
        return $this->db->insert('nx_invoices', [
            'number' => 'INV-' . bin2hex(random_bytes(4)), 'user_id' => $user->id, 'service_id' => $serviceId, 'type' => $type, 'status' => $status, 'currency' => $currency,
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'due_at' => $date, 'paid_at' => $status === 'paid' ? $date : null, 'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    private function fresh(User $user): User
    {
        return $this->app->container()->get(UserRepository::class)->find($user->id) ?? throw new \RuntimeException('missing');
    }

    public function testTimelineWithEstimatedRenewalsAndCreditInDateOrder(): void
    {
        $user = $this->createUser();
        $this->db->update('nx_users', ['credit_balance' => 1000], ['id' => $user->id]);
        $other = $this->createUser();
        $a = $this->service($user, ['name' => 'Server A', 'recurring_amount' => 899, 'next_due_at' => '2026-12-10 00:00:00']);
        $b = $this->service($user, ['name' => 'Server B', 'recurring_amount' => 600, 'next_recurring_amount' => 500, 'next_due_at' => '2026-12-05 00:00:00']);
        $c = $this->service($user, ['name' => 'Server C', 'next_due_at' => '2026-11-28 00:00:00']);
        $this->invoice($user, 'unpaid', 'renewal', 300, '2026-11-28 00:00:00', $c);
        $this->service($user, ['name' => 'Later', 'next_due_at' => '2027-03-01 00:00:00']);
        $this->service($user, ['name' => 'Cancelled', 'next_due_at' => '2026-12-06 00:00:00', 'cancel_at' => '2026-12-06 00:00:00']);
        $this->service($user, ['name' => 'Ended', 'status' => 'terminated', 'next_due_at' => '2026-12-06 00:00:00']);
        $this->invoice($user, 'unpaid', 'order', 2000, '2026-12-03 00:00:00');
        $this->invoice($other, 'unpaid', 'renewal', 100, '2026-12-02 00:00:00');
        $this->service($other, ['name' => 'Foreign', 'next_due_at' => '2026-12-04 00:00:00']);
        $this->actingAs($user);
        $this->post('/services/' . $a . '/labels', ['nickname' => 'Shop']);

        $entries = $this->app->container()->get(UpcomingPayments::class)->forUser($this->fresh($user));
        $summary = array_map(static fn (array $e): array => [$e['title'], $e['amount'], $e['payer'], $e['estimated'], $e['overdue']], $entries);
        self::assertSame([
            ['Server C', 300, 'credit', false, true],
            [$entries[1]['reference'], 2000, 'manual', false, false],
            ['Server B', 595, 'credit', true, false],
            ['Shop', 1070, 'manual', true, false],
        ], $summary, 'Date order; credit used up in that order; order invoices are never paid automatically; next term price; nickname.');
        self::assertStringStartsWith('INV-', $entries[1]['reference'], 'Invoices without a service: their number.');
        self::assertSame('/services/' . $b, $entries[2]['url']);

        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-widget="payments"', $body);
        self::assertStringContainsString('Paid from credit', $body);
        self::assertStringContainsString('Payment by you', $body);
        self::assertStringNotContainsString('Foreign', $body);
        self::assertNoInlineCode($body);

        // Without automatic credit payment the customer pays everything.
        $this->db->update('nx_users', ['auto_pay_credit' => 0], ['id' => $user->id]);
        $payers = array_column($this->app->container()->get(UpcomingPayments::class)->forUser($this->fresh($user)), 'payer');
        self::assertSame(['manual', 'manual', 'manual', 'manual'], $payers);
    }

    public function testSavedPaymentMethodCoversWhatTheCreditDoesNot(): void
    {
        $user = $this->createUser();
        $this->db->update('nx_users', ['auto_pay_saved' => 1], ['id' => $user->id]);
        $this->service($user, ['name' => 'Server', 'recurring_amount' => 1000, 'next_due_at' => '2026-12-08 00:00:00']);
        $this->service($user, ['name' => 'Tiny', 'recurring_amount' => 30, 'next_due_at' => '2026-12-09 00:00:00']);
        $settings = $this->app->container()->get(SettingsRepository::class);
        foreach (['payments.stripe.enabled' => true, 'payments.stripe.secret_key' => 'sk_test_abc123', 'payments.stripe.saved_methods' => true] as $key => $value) {
            $settings->set($key, $value);
        }
        $now = $this->clock()->nowString();
        $this->db->insert('nx_payment_methods', ['user_id' => $user->id, 'external_id' => 'pm_1', 'customer_ref' => 'cus_1', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'is_default' => 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

        $entries = $this->app->container()->get(UpcomingPayments::class)->forUser($this->fresh($user));
        self::assertSame(['saved', 'manual'], array_column($entries, 'payer'), 'Amounts below 0.50 are not charged automatically.');
        self::assertSame('Visa •••• 4242', $entries[0]['method']);

        $this->actingAs($user);
        self::assertStringContainsString('Charged to Visa •••• 4242', $this->get('/dashboard')->body());
    }

    public function testEmptyTimeline(): void
    {
        $this->actingAs($this->createUser());
        self::assertStringContainsString('No payments due in the next 45 days.', $this->get('/dashboard')->body());
    }

    public function testMonthlySpendingChart(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $this->invoice($user, 'paid', 'renewal', 1190, '2026-12-01 08:00:00');
        $this->invoice($user, 'paid', 'order', 2380, '2026-10-15 10:00:00');
        $this->invoice($user, 'paid', 'renewal', 595, '2026-10-02 10:00:00');
        $this->invoice($user, 'paid', 'renewal', 1000, '2026-11-30 23:30:00'); // 1 December in Berlin
        $this->invoice($user, 'paid', 'credit', 5000, '2026-11-10 10:00:00'); // top-up: not spending
        $this->invoice($user, 'refunded', 'renewal', 700, '2026-11-11 10:00:00');
        $this->invoice($user, 'unpaid', 'renewal', 800, '2026-11-12 10:00:00');
        $this->invoice($user, 'paid', 'renewal', 900, '2025-11-20 10:00:00'); // older than 12 months
        $this->invoice($user, 'paid', 'renewal', 4000, '2026-09-01 10:00:00', null, 'USD');
        $this->invoice($other, 'paid', 'renewal', 9999, '2026-11-01 10:00:00');

        $chart = $this->app->container()->get(SpendingChart::class)->forUser($user->id);
        $amounts = array_combine(array_column($chart['months'], 'key'), array_column($chart['months'], 'amount'));
        self::assertCount(12, $amounts);
        self::assertSame('2026-01', array_key_first($amounts));
        self::assertSame(2190, $amounts['2026-12'], 'Months in the shop time zone.');
        self::assertSame(2975, $amounts['2026-10']);
        self::assertSame(0, $amounts['2026-11']);
        self::assertSame(5165, $chart['total']);
        self::assertTrue($chart['other_currencies']);
        $december = $chart['months'][11];
        self::assertGreaterThan(0, $december['height']);
        self::assertEqualsWithDelta(170 - $december['height'], $december['y'], 0.01);

        $this->actingAs($user);
        $body = $this->get('/invoices')->body();
        self::assertStringContainsString('Spending in the last 12 months', $body);
        self::assertMatchesRegularExpression('#<svg class="dash-bars" viewBox="0 0 900 194" role="img" aria-labelledby="spending-title spending-summary"#', $body);
        self::assertStringContainsString('<th scope="row">Dec 2026</th><td class="text-right">€21.90</td>', $body, 'Table with the same values.');
        self::assertStringContainsString('Invoices in other currencies are not included.', $body);
        self::assertStringNotContainsString('€99.99', $body);
        self::assertNoInlineCode($body);

        $this->actingAs($other);
        self::assertStringNotContainsString('€21.90', $this->get('/invoices')->body());
    }
}
