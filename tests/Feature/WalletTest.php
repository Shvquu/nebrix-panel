<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Billing\CreditService;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * The wallet page (/wallet): balance, paginated credit ledger, the top-up
 * and gift card forms, the auto-pay-from-credit switch (ownership, CSRF,
 * audit log) and the navigation entries that lead to it.
 */
final class WalletTest extends FeatureTestCase
{
    use ShellTestHelpers;

    private SettingsRepository $settings;

    private CreditService $credit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->credit = $this->app->container()->get(CreditService::class);
    }

    public function testWalletShowsTheBalanceAndTheAccountsLedgerOnly(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        self::assertTrue($this->get('/wallet')->isRedirect(), 'Sign-in required.');

        $invoice = $this->makeInvoice($alice, 'RE-W-1', 'paid');
        $this->credit->adjust($alice->id, 5000, 'Top-up by bank transfer', 'manual', null, null);
        $this->credit->adjust($alice->id, -1190, 'Invoice RE-W-1', 'invoice', (string) $invoice, null);
        $this->credit->adjust($bob->id, 777, 'Bob only', 'manual', null, null);
        $this->actingAs($alice);

        $page = $this->get('/wallet')->body();
        self::assertStringContainsString('38.10', $page, 'Balance 50.00 − 11.90.');
        self::assertStringContainsString('Top-up by bank transfer', $page);
        self::assertStringContainsString('href="/invoices/' . $invoice . '">Show invoice</a>', $page);
        self::assertStringContainsString('ui-amount ui-amount--negative', $page);
        self::assertStringContainsString('11.90', $page);
        self::assertStringNotContainsString('Bob only', $page);
        self::assertStringNotContainsString('7.77', $page);
        self::assertStringContainsString('id="top-up"', $page);
        self::assertStringContainsString('action="/invoices/top-up"', $page);
        self::assertStringContainsString('name="amount"', $page);
        self::assertStringContainsString('action="/wallet/auto-pay"', $page);
        self::assertStringContainsString('name="auto_pay_credit" value="1" aria-labelledby="autopay-credit-label" checked', $page, 'Auto-pay from credit is on by default.');
        self::assertStringNotContainsString('action="/account/gift-cards/redeem"', $page, 'Gift cards are off by default.');
        self::assertStringContainsString('<a class="ui-nav__link is-active" href="/wallet" aria-current="page" data-tooltip="Wallet">', $page);
        self::assertStringContainsString('/wallet#top-up', $page, 'The palette command "Top up credit" leads to the wallet.');
        self::assertStringContainsString('2 entries', $page);
        self::assertDoesNotMatchRegularExpression('#\sstyle="#', $page, 'No inline styles.');

        // The gift card form appears with the feature; the old top-up anchor on the invoice page keeps working.
        $this->settings->set('giftcard.enabled', true);
        $page = $this->get('/wallet')->body();
        self::assertStringContainsString('action="/account/gift-cards/redeem"', $page);
        self::assertStringContainsString('name="code"', $page);
        self::assertStringContainsString('id="top-up"', $this->get('/invoices')->body());
    }

    public function testStaffBookingsAreMarkedWithoutLoadingTheStaffAccount(): void
    {
        $customer = $this->createUser();
        $staff = $this->createUser();
        $this->credit->adjust($customer->id, 2500, 'Goodwill credit', 'manual', null, $staff->id);
        $this->credit->adjust($customer->id, 500, 'Own top-up', 'manual', null, $customer->id);

        $history = $this->credit->historyPaginated($customer->id, 1);
        self::assertSame([0, 1], array_map(static fn (array $row): int => (int) $row['by_staff'], $history['items']), 'Newest first.');
        foreach ($history['items'] as $row) {
            self::assertArrayNotHasKey('actor_email', $row, 'The staff e-mail address is not loaded for customer pages.');
            self::assertArrayNotHasKey('actor_id', $row);
        }

        $this->actingAs($customer);
        $page = $this->get('/wallet')->body();
        self::assertSame(1, substr_count($page, 'Booked by our team'));
        self::assertStringNotContainsString($staff->email, $page);
    }

    public function testInvoiceListFiltersByYearAndOffersBulkPaymentOnlyForVisibleInvoices(): void
    {
        $user = $this->createUser();
        $this->credit->adjust($user->id, 5000, 'Top-up', 'manual', null, null);
        $old = $this->makeInvoice($user, 'RE-OLD-1', 'paid');
        $new = $this->makeInvoice($user, 'RE-NEW-1', 'unpaid');
        $this->db->run("UPDATE nx_invoices SET created_at = '2025-03-01 10:00:00' WHERE id = ?", [$old]);
        $this->db->run("UPDATE nx_invoices SET created_at = '2026-03-01 10:00:00' WHERE id = ?", [$new]);
        $this->actingAs($user);

        $page = $this->get('/invoices')->body();
        self::assertStringContainsString('<option value="2025">2025</option>', $page, 'The option value is the year, not a list index.');
        self::assertStringContainsString('<option value="2026">2026</option>', $page);
        self::assertStringContainsString('id="bulk-invoices"', $page);

        $page = $this->get('/invoices', ['year' => '2025'])->body();
        self::assertStringContainsString('<option value="2025" selected>2025</option>', $page);
        self::assertStringContainsString('RE-OLD-1', $page);
        self::assertStringNotContainsString('RE-NEW-1', $page);
        self::assertStringNotContainsString('id="bulk-invoices"', $page, 'Nothing selectable in 2025: no bulk bar.');

        $page = $this->get('/invoices', ['status' => 'paid'])->body();
        self::assertStringNotContainsString('id="bulk-invoices"', $page);
        self::assertStringNotContainsString('data-bulk-item', $page);

        $page = $this->get('/invoices', ['year' => '2026', 'status' => 'unpaid'])->body();
        self::assertStringContainsString('RE-NEW-1', $page);
        self::assertStringContainsString('name="invoices[]" value="' . $new . '" form="bulk-invoices"', $page);
    }

    public function testLedgerIsPaginatedAndEmptyStateOffersTheTopUp(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        $page = $this->get('/wallet')->body();
        self::assertStringContainsString('No credit movements yet.', $page);
        self::assertStringContainsString('<div class="nx-empty', $page);
        self::assertStringContainsString('href="#top-up"', $page);

        for ($i = 1; $i <= 27; $i++) {
            $this->credit->adjust($user->id, 100, 'Entry ' . $i, 'manual', null, null);
        }
        $page = $this->get('/wallet')->body();
        self::assertStringContainsString('Entry 27', $page);
        self::assertStringNotContainsString('Entry 2<', $page, '25 per page, newest first.');
        self::assertStringContainsString('rel="next"', $page);
        self::assertStringContainsString('27 entries', $page);
        $second = $this->get('/wallet', ['page' => '2'])->body();
        self::assertStringContainsString('Entry 1<', $second);
        self::assertStringContainsString('Entry 2<', $second);
        self::assertStringContainsString('rel="prev"', $second);
        self::assertStringContainsString('Page 2 of 2', $second);
    }

    public function testOpenTopUpInvoicesAreListed(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        $this->post('/invoices/top-up', ['amount' => '25.00']);
        $invoice = (array) $this->db->fetchOne("SELECT * FROM nx_invoices WHERE user_id = ? AND type = 'credit'", [$user->id]);
        $page = $this->get('/wallet')->body();
        self::assertStringContainsString('Open top-up invoices', $page);
        self::assertStringContainsString('href="/invoices/' . $invoice['id'] . '">' . $invoice['number'] . '</a>', $page);
        self::assertSame(0, $this->credit->balance($user->id), 'Creating the invoice books no credit.');
    }

    public function testAutoPaySwitchIsAuditedAndNeedsTheCsrfToken(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $this->actingAs($user);
        $flag = fn (int $id): int => (int) $this->db->fetchValue('SELECT auto_pay_credit FROM nx_users WHERE id = ?', [$id]);
        self::assertSame(1, $flag($user->id));

        $this->assertRedirect($this->post('/wallet/auto-pay', []), '/wallet');
        self::assertSame(0, $flag($user->id));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'wallet.auto_pay_credit_off' AND actor_id = ? AND target_id = ?", [$user->id, (string) $user->id]));
        self::assertStringContainsString('name="auto_pay_credit" value="1" aria-labelledby="autopay-credit-label" data-switch-submit', $this->get('/wallet')->body());

        $this->post('/wallet/auto-pay', ['auto_pay_credit' => '1']);
        self::assertSame(1, $flag($user->id));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'wallet.auto_pay_credit_on' AND actor_id = ?", [$user->id]));
        self::assertSame(1, $flag($other->id), 'Only the signed-in account changes.');

        self::assertSame(419, $this->post('/wallet/auto-pay', [], false)->status(), 'No CSRF token: rejected.');
        self::assertSame(1, $flag($user->id));

        // The switch follows the operator setting: without it the page has no switch and the request changes nothing.
        $this->settings->set('billing.auto_pay_credit', false);
        self::assertStringNotContainsString('action="/wallet/auto-pay"', $this->get('/wallet')->body());
        $this->assertRedirect($this->post('/wallet/auto-pay', []), '/wallet');
        self::assertSame(1, $flag($user->id));
        self::assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action LIKE 'wallet.auto_pay_credit_%'"));

        // Without account credit there is neither a top-up form nor a switch.
        $this->settings->set('billing.auto_pay_credit', true);
        $this->settings->set('payments.credit.enabled', false);
        $page = $this->get('/wallet')->body();
        self::assertSame(200, $this->get('/wallet')->status());
        self::assertStringNotContainsString('action="/invoices/top-up"', $page);
        self::assertStringNotContainsString('action="/wallet/auto-pay"', $page);
    }
}
