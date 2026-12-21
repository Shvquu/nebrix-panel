<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Billing\Coupons\CouponService;
use Nebrix\Billing\OrderService;
use Nebrix\Customer\CustomerService;
use Nebrix\Payment\PaymentService;
use Nebrix\Referral\ReferralService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Refer a friend: link and registration, qualification by a real payment,
 * reward after the holding period, refunds, limits, review of self-referrals.
 */
final class ReferralTest extends FeatureTestCase
{
    private ReferralService $referrals;
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 10:00:00'));
        $this->referrals = $this->app->container()->get(ReferralService::class);
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('referral.enabled', true);
        $this->settings->set('referral.reward', '10.00');
        $this->settings->set('referral.min_amount', '5.00');
    }

    private function product(int $price): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'dedicated', 'name' => 'Root ' . $price, 'slug' => 'root-' . $price . '-' . random_int(1, 99999), 'price' => $price, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => [],
        ]);
    }

    /**
     * @return array{order_id: int, invoice_id: int, paid: bool}
     */
    private function order(User $customer, int $price, ?string $coupon = null): array
    {
        return $this->app->container()->get(OrderService::class)->place($customer, $this->product($price), ['hostname' => 'srv' . random_int(1, 99999)], '127.0.0.1', $coupon);
    }

    private function pay(int $invoiceId, string $gateway, string $reference): void
    {
        $total = (int) $this->db->fetchValue('SELECT `total` FROM `nx_invoices` WHERE `id` = ?', [$invoiceId]);
        self::assertTrue($this->app->container()->get(PaymentService::class)->recordPayment($gateway, $reference, $invoiceId, $total, 'EUR')->isSuccessful());
    }

    /** A referred customer (as if registered through the link). */
    private function referred(User $referrer, string $ip = '203.0.113.9'): User
    {
        $customer = $this->createUser();
        $this->referrals->attach($customer->id, $this->referrals->codeFor($referrer->id), $ip);

        return $customer;
    }

    private function referralStatus(User $referred): string
    {
        return (string) $this->db->fetchValue('SELECT `status` FROM `nx_referrals` WHERE `referred_id` = ?', [$referred->id]);
    }

    private function credit(User $user): int
    {
        return (int) $this->db->fetchValue('SELECT `credit_balance` FROM `nx_users` WHERE `id` = ?', [$user->id]);
    }

    private function later(string $modify): void
    {
        $this->clock()->freeze($this->clock()->now()->modify($modify));
    }

    public function testLinkRegistrationAndRewardAfterTheHoldingPeriod(): void
    {
        $this->settings->set('referral.welcome', '2.50');
        $referrer = $this->createUser();
        $code = $this->referrals->codeFor($referrer->id);
        self::assertTrue(ReferralService::isValidCode($code));
        self::assertSame($code, $this->referrals->codeFor($referrer->id), 'The code stays the same.');

        // The link remembers the code (also typed in lower case) and leads to the registration.
        $this->assertRedirect($this->get('/r/' . strtolower($code)), '/register');
        self::assertSame($code, $this->cookies[ReferralService::COOKIE] ?? null);
        self::assertStringContainsString('value="' . $code . '"', $this->get('/register')->body());

        $this->post('/register', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
            'password' => 'Compiler-Pioneer-1906', 'password_confirmation' => 'Compiler-Pioneer-1906', 'accept_terms' => '1', 'start_immediately' => '1', 'referral_code' => $code,
        ]);
        $referredId = (int) $this->db->fetchValue('SELECT `id` FROM `nx_users` WHERE `email` = ?', ['ada@example.test']);
        self::assertGreaterThan(0, $referredId);
        self::assertSame($referrer->id, (int) $this->db->fetchValue('SELECT `referred_by` FROM `nx_users` WHERE `id` = ?', [$referredId]));
        self::assertArrayNotHasKey(ReferralService::COOKIE, $this->cookies, 'The cookie is removed after the registration.');
        $this->db->update('nx_users', ['status' => User::STATUS_ACTIVE, 'email_verified_at' => $this->clock()->nowString()], ['id' => $referredId]);
        $referred = $this->app->container()->get(UserRepository::class)->find($referredId);
        self::assertNotNull($referred);
        self::assertSame(ReferralService::PENDING, $this->referralStatus($referred));

        // Ordered, not yet paid: nothing happens.
        $order = $this->order($referred, 1000);
        $this->referrals->process();
        self::assertSame(ReferralService::PENDING, $this->referralStatus($referred));

        // Paid by bank transfer: qualified, but rewarded only after the holding period.
        $this->later('+2 hours');
        $this->pay($order['invoice_id'], 'manual', 'bank-1');
        self::assertSame(['qualified' => 1, 'rewarded' => 0, 'reset' => 0, 'reversed' => 0, 'held' => 0], $this->referrals->process());
        self::assertSame($order['invoice_id'], (int) $this->db->fetchValue('SELECT `invoice_id` FROM `nx_referrals` WHERE `referred_id` = ?', [$referred->id]));
        $this->later('+13 days');
        $this->referrals->process();
        self::assertSame(ReferralService::QUALIFIED, $this->referralStatus($referred));
        self::assertSame(0, $this->credit($referrer));

        $this->later('+1 day');
        self::assertSame(1, $this->referrals->process()['rewarded']);
        self::assertSame(ReferralService::REWARDED, $this->referralStatus($referred));
        self::assertSame(1000, $this->credit($referrer));
        self::assertSame(250, $this->credit($referred));
        self::assertSame(['Referral reward', 'referral'], array_values((array) $this->db->fetchOne('SELECT `reason`, `reference_type` FROM `nx_credit_ledger` WHERE `user_id` = ?', [$referrer->id])));
        self::assertSame($referrer->email, $this->lastMail('referral_reward')['to'] ?? null);
        self::assertSame('ada@example.test', $this->lastMail('referral_welcome')['to'] ?? null);

        // Processing again changes nothing.
        $this->later('+1 day');
        self::assertSame(['qualified' => 0, 'rewarded' => 0, 'reset' => 0, 'reversed' => 0, 'held' => 0], $this->referrals->process());
        self::assertSame(1000, $this->credit($referrer));

        // The referrer's page: link, statistics – but not who registered.
        $this->actingAs($referrer);
        $page = $this->get('/account/referrals')->body();
        self::assertStringContainsString('/r/' . $code, $page);
        self::assertStringContainsString('Rewarded', $page);
        self::assertStringContainsString('€10.00', $page);
        self::assertStringNotContainsString('ada@example.test', $page);
        self::assertStringNotContainsString('Lovelace', $page);
    }

    public function testOnlyRealPaymentsAboveTheMinimumQualify(): void
    {
        $this->settings->set('referral.min_amount', '15.00');
        $referrer = $this->createUser();
        $referred = $this->referred($referrer);

        $small = $this->order($referred, 1000);
        $this->pay($small['invoice_id'], 'manual', 'bank-small');
        $fromCredit = $this->order($referred, 2000);
        $this->pay($fromCredit['invoice_id'], 'credit', 'credit-' . $fromCredit['invoice_id']);
        $this->app->container()->get(CouponService::class)->save(null, [
            'code' => 'FREE', 'type' => 'percent', 'value' => 10000, 'duration' => 'once', 'max_uses_per_customer' => 1, 'is_active' => true,
        ], 1);
        self::assertTrue($this->order($referred, 3000, 'FREE')['paid'], 'Free order.');
        $this->referrals->process();
        self::assertSame(ReferralService::PENDING, $this->referralStatus($referred), 'Below the minimum, paid from credit or free: no reward.');

        $real = $this->order($referred, 2000);
        $this->pay($real['invoice_id'], 'stripe', 'pi_test_123');
        $this->referrals->process();
        self::assertSame(ReferralService::QUALIFIED, $this->referralStatus($referred));
        self::assertSame($real['invoice_id'], (int) $this->db->fetchValue('SELECT `invoice_id` FROM `nx_referrals` WHERE `referred_id` = ?', [$referred->id]));
    }

    public function testRefundsResetAndTheMonthlyLimitHolds(): void
    {
        $this->settings->set('referral.monthly_limit', 1);
        $referrer = $this->createUser();

        // Refunded during the holding period: no reward, the referral waits for another payment.
        $refunded = $this->referred($referrer);
        $order = $this->order($refunded, 1000);
        $this->pay($order['invoice_id'], 'manual', 'bank-r');
        $this->referrals->process();
        $total = (int) $this->db->fetchValue('SELECT `total` FROM `nx_invoices` WHERE `id` = ?', [$order['invoice_id']]);
        $this->app->container()->get(PaymentService::class)->recordRefund('manual', 'refund-r', 'bank-r', $total, 'EUR');
        $this->later('+15 days');
        self::assertSame(1, $this->referrals->process()['reset']);
        self::assertSame(ReferralService::PENDING, $this->referralStatus($refunded));
        self::assertSame(0, $this->credit($referrer));

        // Two qualified referrals, limit 1 per month: the second one waits for the next month.
        $first = $this->referred($referrer);
        $second = $this->referred($referrer);
        foreach ([$first, $second] as $i => $customer) {
            $paid = $this->order($customer, 1000);
            $this->pay($paid['invoice_id'], 'manual', 'bank-m' . $i);
        }
        $this->referrals->process();
        $this->later('+14 days');
        self::assertSame(1, $this->referrals->process()['rewarded']);
        self::assertSame([ReferralService::REWARDED, ReferralService::QUALIFIED], [$this->referralStatus($first), $this->referralStatus($second)]);
        self::assertSame(1000, $this->credit($referrer));

        // A suspended referred account waits until staff decide.
        $this->db->update('nx_users', ['status' => User::STATUS_SUSPENDED], ['id' => $second->id]);
        // A chargeback on a qualifying payment: the referral never qualifies.
        $disputed = $this->referred($referrer);
        $paid = $this->order($disputed, 1000);
        $this->pay($paid['invoice_id'], 'manual', 'bank-dispute');
        $this->app->container()->get(PaymentService::class)->recordDispute('manual', 'dp_1', 'bank-dispute', null, null);
        $this->referrals->process();
        self::assertSame(ReferralService::PENDING, $this->referralStatus($disputed), 'Disputed payments do not qualify.');

        $this->clock()->freeze(new DateTimeImmutable('2026-08-01 00:30:00'));
        self::assertSame(0, $this->referrals->process()['rewarded']);
        $this->db->update('nx_users', ['status' => User::STATUS_ACTIVE], ['id' => $second->id]);
        self::assertSame(1, $this->referrals->process()['rewarded']);
        self::assertSame(2000, $this->credit($referrer));

        // Refunded after the reward: the reward is taken back.
        $invoice = (int) $this->db->fetchValue('SELECT `invoice_id` FROM `nx_referrals` WHERE `referred_id` = ?', [$first->id]);
        $total = (int) $this->db->fetchValue('SELECT `total` FROM `nx_invoices` WHERE `id` = ?', [$invoice]);
        $reference = (string) $this->db->fetchValue("SELECT `reference` FROM `nx_transactions` WHERE `invoice_id` = ? AND `type` = 'payment'", [$invoice]);
        $this->app->container()->get(PaymentService::class)->recordRefund('manual', 'refund-late', $reference, $total, 'EUR');
        self::assertSame(1, $this->referrals->process()['reversed']);
        self::assertSame([ReferralService::REJECTED, 1000], [$this->referralStatus($first), $this->credit($referrer)]);
    }

    public function testSelfReferralsAreHeldForReviewAndStaffDecide(): void
    {
        $referrer = $this->createUser();
        $this->db->insert('nx_login_history', ['user_id' => $referrer->id, 'identifier' => $referrer->email, 'ip' => '192.0.2.44', 'user_agent' => 'x', 'success' => 1, 'created_at' => $this->clock()->nowString()]);

        $suspicious = $this->referred($referrer, '192.0.2.44');
        $other = $this->referred($referrer, '192.0.2.44');
        self::assertSame([ReferralService::REVIEW, ReferralService::REVIEW], [$this->referralStatus($suspicious), $this->referralStatus($other)]);
        $order = $this->order($suspicious, 1000);
        $this->pay($order['invoice_id'], 'manual', 'bank-s');
        $this->referrals->process();
        self::assertSame(ReferralService::REVIEW, $this->referralStatus($suspicious), 'Held referrals do not qualify on their own.');

        // Support staff may look but not decide.
        $this->actingAs($this->createUser(Role::SUPPORT));
        $id = (int) $this->db->fetchValue('SELECT `id` FROM `nx_referrals` WHERE `referred_id` = ?', [$suspicious->id]);
        $list = $this->get('/admin/referrals')->body();
        self::assertStringContainsString($suspicious->email, $list);
        self::assertStringContainsString('192.0.2.44', $list);
        self::assertSame(403, $this->post('/admin/referrals/' . $id . '/approve')->status());

        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/referrals/' . $id . '/approve');
        self::assertSame(ReferralService::PENDING, $this->referralStatus($suspicious));
        $this->referrals->process();
        self::assertSame(ReferralService::QUALIFIED, $this->referralStatus($suspicious));

        $otherId = (int) $this->db->fetchValue('SELECT `id` FROM `nx_referrals` WHERE `referred_id` = ?', [$other->id]);
        $this->post('/admin/referrals/' . $otherId . '/reject', ['reason' => 'Same person.']);
        self::assertSame([ReferralService::REJECTED, 'Same person.'], array_values((array) $this->db->fetchOne('SELECT `status`, `note` FROM `nx_referrals` WHERE `id` = ?', [$otherId])));
        $this->post('/admin/referrals/' . $otherId . '/approve');
        self::assertSame(ReferralService::REJECTED, $this->referralStatus($other), 'Rejected stays rejected.');
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'referral.rejected'"));

        // The sign-up address is removed after the login-history retention period.
        $this->later('+181 days');
        $this->referrals->process();
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_referrals` WHERE `signup_ip` IS NOT NULL'));
    }

    private function signedIn(User $user, string $ip): void
    {
        $this->db->insert('nx_login_history', ['user_id' => $user->id, 'identifier' => $user->email, 'ip' => $ip, 'user_agent' => 'x', 'success' => 1, 'created_at' => $this->clock()->nowString()]);
    }

    /** A referred customer with a paid qualifying order; returns the referral status after the next run. */
    private function qualifyAfterPayment(User $referred): string
    {
        $order = $this->order($referred, 1000);
        $this->pay($order['invoice_id'], 'manual', 'bank-' . $order['invoice_id']);
        $this->referrals->process();

        return $this->referralStatus($referred);
    }

    public function testSelfReferralChecksCompareNetworksIbansAddressesAndPaymentMethods(): void
    {
        // Sign-up: IPv6 addresses of the same /64 as the referrer's sign-in are held, IPv4 needs the same address.
        $referrer = $this->createUser();
        $this->signedIn($referrer, '2001:db8:4:7::10');
        $this->signedIn($referrer, '192.0.2.10');
        self::assertSame(ReferralService::REVIEW, $this->referralStatus($this->referred($referrer, '2001:db8:4:7:abcd::99')));
        self::assertSame(ReferralService::PENDING, $this->referralStatus($this->referred($referrer, '2001:db8:4:8::10')));
        self::assertSame(ReferralService::PENDING, $this->referralStatus($this->referred($referrer, '192.0.2.11')));
        self::assertSame(ReferralService::REVIEW, $this->referralStatus($this->referred($referrer, '192.0.2.10')));

        // Before qualifying: the referred customer signed in from the referrer's network later on.
        $later = $this->referred($referrer, '198.51.100.20');
        $this->signedIn($later, '2001:db8:4:7::77');
        self::assertSame(ReferralService::REVIEW, $this->qualifyAfterPayment($later));
        $row = (array) $this->db->fetchOne('SELECT * FROM `nx_referrals` WHERE `referred_id` = ?', [$later->id]);
        self::assertSame(['Possible self-referral: both accounts signed in from the same network.', null], [$row['note'], $row['invoice_id']]);
        $audit = (array) $this->db->fetchOne("SELECT * FROM `nx_audit_log` WHERE `action` = 'referral.held' AND `target_id` = ?", [(string) $row['id']]);
        self::assertSame(['network'], json_decode((string) $audit['details'], true)['reasons'] ?? null);

        // The same billing name and address (spelled differently).
        $address = ['first_name' => 'Erika', 'last_name' => 'Musterfrau', 'address_line1' => 'Lindenstraße 12', 'postcode' => '50667', 'city' => 'Köln', 'country' => 'DE'];
        $owner = $this->createUser(Role::CUSTOMER, $address);
        $twin = $this->createUser(Role::CUSTOMER, ['first_name' => 'ERIKA', 'address_line1' => 'Lindenstr. 12'] + $address);
        $this->referrals->attach($twin->id, $this->referrals->codeFor($owner->id), '198.51.100.21');
        self::assertSame(ReferralService::REVIEW, $this->qualifyAfterPayment($twin));
        self::assertStringContainsString('same billing name and address', (string) $this->db->fetchValue('SELECT `note` FROM `nx_referrals` WHERE `referred_id` = ?', [$twin->id]));
        // Same address, another person (e.g. a flatmate): not held.
        $flatmate = $this->createUser(Role::CUSTOMER, ['first_name' => 'Hans'] + $address);
        $this->referrals->attach($flatmate->id, $this->referrals->codeFor($owner->id), '198.51.100.22');
        self::assertSame(ReferralService::QUALIFIED, $this->qualifyAfterPayment($flatmate));

        // The same IBAN: the referrer's partner payout account paid the referred customer's invoice by bank transfer.
        $this->settings->set('partner.enabled', true);
        $partner = $this->createUser();
        $this->app->container()->get(\Nebrix\Finance\Partner\PartnerService::class)->join($partner, '203.0.113.1');
        $this->app->container()->get(\Nebrix\Finance\Partner\PartnerService::class)->saveDetails($partner->id, 'DE89 3704 0044 0532 0130 00', 'P', '', '203.0.113.1');
        $payer = $this->referred($partner, '198.51.100.23');
        $order = $this->order($payer, 1000);
        $this->pay($order['invoice_id'], 'bank', 'bank-iban-1');
        $import = $this->db->insert('nx_bank_imports', ['format' => 'camt053', 'filename' => 's.xml', 'file_sha256' => str_repeat('a', 64), 'created_at' => $this->clock()->nowString()]);
        $this->db->insert('nx_bank_entries', ['import_id' => $import, 'entry_hash' => str_repeat('b', 64), 'booking_date' => '2026-07-01', 'direction' => 'credit', 'amount' => 1190, 'currency' => 'EUR',
            'counterparty_iban' => 'DE89370400440532013000', 'status' => 'matched', 'invoice_id' => $order['invoice_id'], 'created_at' => $this->clock()->nowString()]);
        $this->referrals->process();
        self::assertSame(ReferralService::REVIEW, $this->referralStatus($payer));
        self::assertStringContainsString('same IBAN', (string) $this->db->fetchValue('SELECT `note` FROM `nx_referrals` WHERE `referred_id` = ?', [$payer->id]));

        // The same saved card (brand, last four digits, expiry).
        $cardOwner = $this->createUser();
        $cardUser = $this->referred($cardOwner, '198.51.100.24');
        $methods = $this->app->container()->get(\Nebrix\Payment\PaymentMethodRepository::class);
        $card = ['type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'country' => 'DE'];
        $methods->save($cardOwner->id, 'stripe', 'pm_owner1', 'cus_owner1', $card);
        $methods->save($cardUser->id, 'stripe', 'pm_user1', 'cus_user1', $card);
        self::assertSame(ReferralService::REVIEW, $this->qualifyAfterPayment($cardUser));
        self::assertStringContainsString('same payment card', (string) $this->db->fetchValue('SELECT `note` FROM `nx_referrals` WHERE `referred_id` = ?', [$cardUser->id]));
        // Another card of the same brand: not held.
        $otherUser = $this->referred($cardOwner, '198.51.100.25');
        $methods->save($otherUser->id, 'stripe', 'pm_user2', 'cus_user2', ['last4' => '1881'] + $card);
        self::assertSame(ReferralService::QUALIFIED, $this->qualifyAfterPayment($otherUser));

        // Staff clear a held referral: it qualifies and is not held again.
        $this->actingAs($this->createUser(Role::ADMIN));
        $id = (int) $this->db->fetchValue('SELECT `id` FROM `nx_referrals` WHERE `referred_id` = ?', [$cardUser->id]);
        $this->post('/admin/referrals/' . $id . '/approve');
        self::assertNotNull($this->db->fetchValue('SELECT `reviewed_at` FROM `nx_referrals` WHERE `id` = ?', [$id]));
        $this->referrals->process();
        self::assertSame(ReferralService::QUALIFIED, $this->referralStatus($cardUser));
        self::assertStringContainsString('Possible self-referral', $this->get('/admin/referrals')->body());
    }

    public function testInvalidCodesDisabledFeatureAndClosedAccounts(): void
    {
        $referrer = $this->createUser();
        $code = $this->referrals->codeFor($referrer->id);

        // A mistyped code is reported; the visitor can correct or remove it.
        $this->post('/register', [
            'first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob@example.test',
            'password' => 'Compiler-Pioneer-1906', 'password_confirmation' => 'Compiler-Pioneer-1906', 'accept_terms' => '1', 'start_immediately' => '1', 'referral_code' => 'WRONG234',
        ]);
        self::assertNull($this->db->fetchValue('SELECT `id` FROM `nx_users` WHERE `email` = ?', ['bob@example.test']));
        self::assertStringContainsString('This referral code is not valid.', $this->get('/register')->body());
        $this->get('/r/WRONG234');
        self::assertArrayNotHasKey(ReferralService::COOKIE, $this->cookies);

        // Closing an account ends its open referrals and the code stops working.
        $referred = $this->referred($referrer);
        $this->app->container()->get(CustomerService::class)->closeAndAnonymize($referrer, $referrer->id, null);
        self::assertSame(ReferralService::REJECTED, $this->referralStatus($referred));
        self::assertNull($this->referrals->referrerByCode($code));

        // Switched off: no page, no cookie, codes are ignored.
        $other = $this->createUser();
        $otherCode = $this->referrals->codeFor($other->id);
        $this->settings->set('referral.enabled', false);
        $this->get('/r/' . $otherCode);
        self::assertArrayNotHasKey(ReferralService::COOKIE, $this->cookies);
        $this->actingAs($other);
        self::assertSame(404, $this->get('/account/referrals')->status());
        self::assertStringNotContainsString('/account/referrals', $this->get('/dashboard')->body());
        $late = $this->createUser();
        $this->referrals->attach($late->id, $otherCode, '203.0.113.1');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_referrals` WHERE `referred_id` = ?', [$late->id]));
    }
}
