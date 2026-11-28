<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Billing\CreditService;
use Nebrix\Billing\FraudCheck;
use Nebrix\Billing\OrderRepository;
use Nebrix\Finance\GiftCards\GiftCardSales;
use Nebrix\Finance\GiftCards\GiftCardService;
use Nebrix\Payment\PaymentService;
use Nebrix\Provisioning\FulfilOrderJob;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Fraud check of paid orders before they are set up and of gift card
 * purchases before their code is issued.
 */
final class FraudCheckTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:00:00'));
        $this->app->container()->get(SettingsRepository::class)->set('fraud.enabled', true);
    }

    private function order(User $user, string $ip = '198.51.100.7', int $total = 1190, string $status = 'pending'): int
    {
        [$id] = $this->app->container()->get(OrderRepository::class)->create(
            ['number' => 'ORD-' . bin2hex(random_bytes(3)), 'user_id' => $user->id, 'status' => $status, 'currency' => 'EUR', 'subtotal' => $total, 'tax' => 0, 'total' => $total, 'ip' => $ip],
            [['description' => 'LXC Small', 'unit_price' => $total, 'tax_rate_bp' => 0, 'billing_cycle' => 'monthly']],
        );

        return $id;
    }

    /** Runs the fulfilment job: true when it went on to set the order up. */
    private function fulfils(int $orderId): bool
    {
        try {
            $this->app->container()->get(FulfilOrderJob::class)->handle(['order_id' => $orderId]);

            return false;
        } catch (PermanentJobFailure) {
            return true; // reached the fulfilment (these test orders are not paid)
        }
    }

    private function fraudStatus(int $orderId): ?string
    {
        $value = $this->db->fetchValue('SELECT fraud_status FROM nx_orders WHERE id = ?', [$orderId]);

        return is_string($value) ? $value : null;
    }

    public function testInconspicuousOrdersPassAndThrowAwayAddressesAreHeld(): void
    {
        $clean = $this->order($this->createUser(attributes: ['country' => 'DE']));
        self::assertTrue($this->fulfils($clean));
        self::assertSame('clear', $this->fraudStatus($clean));

        $suspicious = $this->order($this->createUser(attributes: ['email' => 'buyer@mailinator.com', 'country' => 'DE']), total: 50000);
        self::assertFalse($this->fulfils($suspicious), 'Held: not set up.');
        self::assertSame('review', $this->fraudStatus($suspicious));
        self::assertTrue($this->mailQueued('order_review'));
        $reasons = array_column(json_decode((string) $this->db->fetchValue('SELECT fraud_reasons FROM nx_orders WHERE id = ?', [$suspicious]), true), 'rule');
        self::assertSame(['disposable_email', 'new_account_high_value'], $reasons);
        self::assertFalse($this->fulfils($suspicious), 'Stays held on retries.');
    }

    public function testStaffApproveOrRejectHeldOrders(): void
    {
        $customer = $this->createUser(attributes: ['email' => 'x@sub.yopmail.com', 'country' => 'DE']);
        $first = $this->order($customer, total: 50000);
        $second = $this->order($customer, total: 50000);
        $this->fulfils($first);
        $this->fulfils($second);

        $this->actingAs($customer);
        self::assertSame(403, $this->get('/admin/orders/review')->status());
        $this->actingAs($this->createUser(Role::SUPPORT));
        self::assertSame(200, $this->get('/admin/orders/review')->status());
        self::assertSame(403, $this->post('/admin/orders/review/' . $first . '/approve')->status(), 'Viewing is not deciding.');

        $this->actingAs($this->createUser(Role::ADMIN));
        $page = $this->get('/admin/orders/review')->body();
        self::assertStringContainsString('yopmail.com', $page);
        $this->post('/admin/orders/review/' . $first . '/approve');
        self::assertSame('approved', $this->fraudStatus($first));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_jobs WHERE unique_key = ?', ['order.fulfil:' . $first . ':approved']));
        self::assertTrue($this->fulfils($first), 'Approved orders are set up.');

        $this->post('/admin/orders/review/' . $second . '/reject');
        self::assertSame('rejected', $this->fraudStatus($second));
        self::assertFalse($this->fulfils($second));
        $this->post('/admin/orders/review/' . $second . '/approve');
        self::assertSame('rejected', $this->fraudStatus($second), 'Decisions are final.');

        // An earlier rejection counts for the next order of the customer.
        $third = $this->order($customer);
        self::assertContains('previously_rejected', array_column($this->app->container()->get(FraudCheck::class)->assess((array) $this->db->fetchOne('SELECT * FROM nx_orders WHERE id = ?', [$third]))['reasons'], 'rule'));
    }

    public function testSharedIpChargebacksAndPaymentCountry(): void
    {
        $ip = '203.0.113.50';
        $fraudster = $this->createUser(attributes: ['country' => 'DE']);
        $this->order($fraudster, $ip);
        $this->db->insert('nx_transactions', ['user_id' => $fraudster->id, 'gateway' => 'stripe', 'type' => 'dispute', 'status' => 'completed', 'reference' => 'dp_1', 'amount' => 1190, 'currency' => 'EUR', 'created_at' => '2026-06-20 10:00:00', 'updated_at' => '2026-06-20 10:00:00']);
        $this->order($this->createUser(attributes: ['country' => 'DE']), $ip);

        $customer = $this->createUser(attributes: ['country' => 'DE']);
        $orderId = $this->order($customer, $ip);
        $this->db->insert('nx_invoices', ['number' => 'INV-F-1', 'user_id' => $customer->id, 'order_id' => $orderId, 'type' => 'order', 'status' => 'paid', 'currency' => 'EUR', 'subtotal' => 1190, 'tax' => 0, 'total' => 1190, 'tax_country' => 'DE', 'payment_country' => 'NG', 'due_at' => '2026-06-25 12:00:00', 'created_at' => '2026-06-25 12:00:00', 'updated_at' => '2026-06-25 12:00:00']);

        $result = $this->app->container()->get(FraudCheck::class)->assess((array) $this->db->fetchOne('SELECT * FROM nx_orders WHERE id = ?', [$orderId]));
        self::assertSame(['payment_country_mismatch', 'shared_ip', 'ip_with_chargebacks'], array_column($result['reasons'], 'rule'));
        self::assertSame(80, $result['score']);
        self::assertFalse($this->fulfils($orderId));
    }

    /** A paid gift card purchase (card payment with the payer's country, as the providers report it). */
    private function buyGiftCard(User $buyer, int $value, string $reference, ?string $payerCountry): int
    {
        $invoiceId = $this->app->container()->get(GiftCardSales::class)->createInvoice($buyer, $value);
        self::assertTrue($this->app->container()->get(PaymentService::class)->recordPayment('stripe', $reference, $invoiceId, $value, 'EUR', array_filter(['payer_country' => $payerCountry]))->isSuccessful());

        return $invoiceId;
    }

    public function testSuspiciousGiftCardPurchasesAreHeldAndTheCodeIsIssuedOnlyAfterApproval(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('giftcard.enabled', true);
        $settings->set('giftcard.sale_enabled', true);
        $cards = fn (int $invoice): int => (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_gift_cards WHERE invoice_id = ?', [$invoice]);

        // Throw-away address and a card from another country: held, no code.
        $carder = $this->createUser(attributes: ['email' => 'x@mailinator.com', 'country' => 'DE']);
        $this->db->update('nx_users', ['created_at' => '2026-05-01 10:00:00'], ['id' => $carder->id]);
        $held = $this->buyGiftCard($carder, 20000, 'pi_gc_held', 'NG');
        self::assertSame(0, $cards($held), 'No code before the review.');
        self::assertFalse($this->mailQueued('gift_card_purchased'));
        self::assertTrue($this->mailQueued('gift_card_review'));
        $invoice = (array) $this->db->fetchOne('SELECT * FROM nx_invoices WHERE id = ?', [$held]);
        self::assertSame(['paid', 'review', 65], [$invoice['status'], $invoice['fraud_status'], (int) $invoice['fraud_score']]);
        self::assertSame(['disposable_email', 'payment_country_mismatch'], array_column(json_decode((string) $invoice['fraud_reasons'], true), 'rule'), 'The payer country comes from the payment itself.');

        // Listed next to the held orders; viewing is not deciding.
        $this->actingAs($this->createUser(Role::SUPPORT));
        $page = $this->get('/admin/orders/review')->body();
        self::assertStringContainsString((string) $invoice['number'], $page);
        self::assertStringNotContainsString('/admin/orders/review/gift-cards/' . $held . '/approve', $page);
        self::assertSame(403, $this->post('/admin/orders/review/gift-cards/' . $held . '/approve')->status());
        self::assertSame(0, $cards($held));

        // Approved: the code is issued and e-mailed now, once.
        $admin = $this->createUser(Role::ADMIN);
        $this->actingAs($admin);
        self::assertStringContainsString('/admin/orders/review/gift-cards/' . $held . '/approve', $this->get('/admin/orders/review')->body());
        $this->assertRedirect($this->post('/admin/orders/review/gift-cards/' . $held . '/approve'), '/admin/orders/review');
        self::assertSame(1, $cards($held));
        self::assertNotNull($this->lastMail('gift_card_purchased'));
        self::assertSame('approved', $this->db->fetchValue('SELECT fraud_status FROM nx_invoices WHERE id = ?', [$held]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'gift_card.fraud_approved' AND target_id = ? AND actor_id = ?", [$held, $admin->id]));
        $this->post('/admin/orders/review/gift-cards/' . $held . '/approve');
        self::assertSame(1, $cards($held), 'Decided once.');

        // Rejected: never issued, also not by a later approval.
        $rejected = $this->buyGiftCard($carder, 20000, 'pi_gc_rejected', 'NG');
        $this->post('/admin/orders/review/gift-cards/' . $rejected . '/reject');
        $this->post('/admin/orders/review/gift-cards/' . $rejected . '/approve');
        self::assertSame('rejected', $this->db->fetchValue('SELECT fraud_status FROM nx_invoices WHERE id = ?', [$rejected]));
        self::assertSame(0, $cards($rejected));
        self::assertSame(404, $this->post('/admin/orders/review/gift-cards/abc/approve')->status());

        // The rejection counts for the customer's next order.
        $next = $this->order($carder);
        self::assertContains('previously_rejected', array_column($this->app->container()->get(FraudCheck::class)->assess((array) $this->db->fetchOne('SELECT * FROM nx_orders WHERE id = ?', [$next]))['reasons'], 'rule'));

        // Inconspicuous purchases get their code at once; with the check switched off nothing is assessed.
        $clean = $this->buyGiftCard($this->createUser(attributes: ['country' => 'DE']), 2500, 'pi_gc_clean', 'DE');
        self::assertSame(1, $cards($clean));
        self::assertSame('clear', $this->db->fetchValue('SELECT fraud_status FROM nx_invoices WHERE id = ?', [$clean]));
        $settings->set('fraud.enabled', false);
        $unchecked = $this->buyGiftCard($carder, 20000, 'pi_gc_off', 'NG');
        self::assertSame(1, $cards($unchecked));
        self::assertNull($this->db->fetchValue('SELECT fraud_status FROM nx_invoices WHERE id = ?', [$unchecked]));
    }

    /**
     * An order of the customer paid entirely with account credit.
     */
    private function creditOrder(User $user): int
    {
        $orderId = $this->order($user, status: 'paid');
        $this->db->update('nx_orders', ['paid_at' => '2026-06-25 12:00:00'], ['id' => $orderId]);
        $invoiceId = $this->db->insert('nx_invoices', ['number' => 'INV-C-' . $orderId, 'user_id' => $user->id, 'order_id' => $orderId, 'type' => 'order', 'status' => 'paid', 'currency' => 'EUR', 'subtotal' => 1190, 'tax' => 0, 'total' => 1190, 'tax_country' => 'DE', 'due_at' => '2026-06-25 12:00:00', 'created_at' => '2026-06-25 12:00:00', 'updated_at' => '2026-06-25 12:00:00']);
        $this->db->insert('nx_transactions', ['invoice_id' => $invoiceId, 'user_id' => $user->id, 'gateway' => 'credit', 'type' => 'payment', 'status' => 'completed', 'reference' => 'credit-invoice-' . $invoiceId, 'amount' => 1190, 'currency' => 'EUR', 'created_at' => '2026-06-25 12:00:00', 'updated_at' => '2026-06-25 12:00:00']);

        return $orderId;
    }

    /** A paid credit top-up of the user at the given time. */
    private function topUp(User $user, string $at, ?string $paymentCountry, string $billingCountry = 'DE'): void
    {
        $invoiceId = $this->db->insert('nx_invoices', ['number' => 'INV-T-' . bin2hex(random_bytes(3)), 'user_id' => $user->id, 'type' => 'credit', 'status' => 'paid', 'currency' => 'EUR', 'subtotal' => 5000, 'tax' => 0, 'total' => 5000, 'billing_details' => json_encode(['country' => $billingCountry]), 'payment_country' => $paymentCountry, 'due_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $this->clock()->freeze(new DateTimeImmutable($at));
        $this->app->container()->get(CreditService::class)->adjust($user->id, 5000, 'Credit top-up', 'invoice', (string) $invoiceId);
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:00:00'));
    }

    /** @return array<string, int> rule => points */
    private function rules(int $orderId): array
    {
        $result = $this->app->container()->get(FraudCheck::class)->assess((array) $this->db->fetchOne('SELECT * FROM nx_orders WHERE id = ?', [$orderId]));

        return array_column($result['reasons'], 'points', 'rule');
    }

    public function testOrdersPaidWithRecentlyFundedCreditAreScored(): void
    {
        $old = '2026-05-01 10:00:00';

        // Established account, top-up from a foreign card three days ago.
        $foreign = $this->createUser(attributes: ['country' => 'DE']);
        $this->db->update('nx_users', ['created_at' => $old], ['id' => $foreign->id]);
        $this->topUp($foreign, '2026-06-22 09:00:00', 'NG');
        $rules = $this->rules($this->creditOrder($foreign));
        self::assertSame(25, $rules['credit_recently_funded'] ?? null);
        self::assertArrayNotHasKey('new_account_credit_payment', $rules);
        $detail = array_column($this->app->container()->get(FraudCheck::class)->assess((array) $this->db->fetchOne('SELECT * FROM nx_orders WHERE user_id = ?', [$foreign->id]))['reasons'], 'detail', 'rule')['credit_recently_funded'];
        self::assertStringContainsString('DE ≠ NG', $detail);

        // New account paying with credit from a redeemed gift card: both rules.
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('giftcard.enabled', true);
        $code = $this->app->container()->get(GiftCardService::class)->create(5000, 'EUR', null, 1, 'Test', null)['codes'][0]['code'];
        $fresh = $this->createUser(attributes: ['country' => 'DE']);
        $this->db->update('nx_users', ['created_at' => '2026-06-23 08:00:00'], ['id' => $fresh->id]);
        $this->app->container()->get(GiftCardService::class)->redeem($fresh, $code, '198.51.100.40');
        $rules = $this->rules($this->creditOrder($fresh));
        self::assertSame(['credit_recently_funded' => 25, 'new_account_credit_payment' => 15], array_intersect_key($rules, ['credit_recently_funded' => 1, 'new_account_credit_payment' => 1]));

        // New account, top-up from its own country: only the new-account rule.
        $local = $this->createUser(attributes: ['country' => 'DE']);
        $this->db->update('nx_users', ['created_at' => '2026-06-24 08:00:00'], ['id' => $local->id]);
        $this->topUp($local, '2026-06-24 09:00:00', 'DE');
        $rules = $this->rules($this->creditOrder($local));
        self::assertArrayNotHasKey('credit_recently_funded', $rules);
        self::assertSame(15, $rules['new_account_credit_payment'] ?? null);

        // Not counted: a foreign top-up more than 7 days ago, credit granted by staff, orders paid by card.
        $earlier = $this->createUser(attributes: ['country' => 'DE']);
        $this->db->update('nx_users', ['created_at' => $old], ['id' => $earlier->id]);
        $this->topUp($earlier, '2026-06-17 11:00:00', 'NG');
        $this->app->container()->get(CreditService::class)->adjust($earlier->id, 1000, 'Goodwill', 'admin', null, $this->createUser(Role::ADMIN)->id);
        self::assertSame([], array_intersect_key($this->rules($this->creditOrder($earlier)), ['credit_recently_funded' => 1, 'new_account_credit_payment' => 1]));
        $card = $this->createUser(attributes: ['country' => 'DE']);
        $this->topUp($card, '2026-06-24 09:00:00', 'NG');
        $byCard = $this->order($card, status: 'paid');
        $this->db->insert('nx_invoices', ['number' => 'INV-K-1', 'user_id' => $card->id, 'order_id' => $byCard, 'type' => 'order', 'status' => 'paid', 'currency' => 'EUR', 'subtotal' => 1190, 'tax' => 0, 'total' => 1190, 'tax_country' => 'DE', 'payment_country' => 'DE', 'due_at' => '2026-06-25 12:00:00', 'created_at' => '2026-06-25 12:00:00', 'updated_at' => '2026-06-25 12:00:00']);
        self::assertSame([], array_intersect_key($this->rules($byCard), ['credit_recently_funded' => 1, 'new_account_credit_payment' => 1]));

        // Enough for a review together with the other rules (here: a throw-away address).
        $carder = $this->createUser(attributes: ['email' => 'c@mailinator.com', 'country' => 'DE']);
        $this->topUp($carder, '2026-06-25 10:00:00', 'NG');
        $order = $this->creditOrder($carder);
        self::assertFalse($this->fulfils($order));
        self::assertSame('review', $this->fraudStatus($order));
    }

    public function testCustomDomainsAndTheSwitch(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('fraud.blocked_email_domains', "example-trash.test\nother.test");
        $settings->set('fraud.review_score', 40);
        $order = $this->order($this->createUser(attributes: ['email' => 'a@mx.example-trash.test', 'country' => 'DE']));
        self::assertFalse($this->fulfils($order));

        $settings->set('fraud.enabled', false);
        $other = $this->order($this->createUser(attributes: ['email' => 'b@other.test', 'country' => 'DE']));
        self::assertTrue($this->fulfils($other));
        self::assertNull($this->fraudStatus($other), 'Not assessed while switched off.');
    }
}
