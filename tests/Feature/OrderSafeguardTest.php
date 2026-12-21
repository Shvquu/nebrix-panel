<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use Nebrix\Auth\User;
use Nebrix\Billing\Bundles\BundleService;
use Nebrix\Billing\Cart\CartService;
use Nebrix\Billing\CreditService;
use Nebrix\Billing\InvoiceRepository;
use Nebrix\Billing\InvoiceService;
use Nebrix\Billing\OrderException;
use Nebrix\Billing\OrderService;
use Nebrix\Billing\Sales\SaleService;
use Nebrix\Payment\CreditGateway;
use Nebrix\Payment\GatewayRegistry;
use Nebrix\Payment\PaymentService;
use Nebrix\Provisioning\ProvisioningService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Repository\UserRepository;
use Nebrix\Scheduler\Scheduler;
use Nebrix\Service\Addon\AddonRepository;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Safeguards of the order prices (security review): no combination of
 * discounts makes a line, an order or an invoice negative, no gateway pays
 * a total of 0 or less, first-period bundles keep permanent promotions for
 * the renewals, add-on quantities cannot be split over several keys, a cart
 * is ordered once, a permanent bundle ends with its services and
 * first-period-only discounts can be capped.
 */
final class OrderSafeguardTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 12:00:00'));
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $extra
     */
    private function product(string $category, string $slug, int $price, array $config, array $extra = []): int
    {
        return $this->app->container()->get(ProductRepository::class)->create($extra + [
            'category' => $category, 'name' => ucfirst($slug), 'slug' => $slug, 'price' => $price, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => $config,
        ]);
    }

    private function coupon(string $code, int $percentBp, string $duration = 'once'): void
    {
        $this->db->insert('nx_coupons', ['code' => $code, 'type' => 'percent', 'value' => $percentBp, 'duration' => $duration, 'max_uses_per_customer' => 5, 'is_active' => 1, 'uses' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    private function sale(int $percentBp, bool $permanent): int
    {
        return $this->app->container()->get(SaleService::class)->save(null, [
            'name' => 'Summer', 'banner_text' => null, 'discount_bp' => $percentBp, 'permanent' => $permanent, 'scope' => 'all', 'categories' => [], 'product_ids' => [],
            'starts_at' => '2026-06-01 00:00:00', 'ends_at' => '2026-08-01 00:00:00', 'show_banner' => false, 'is_active' => true,
        ], 1);
    }

    /**
     * @param list<array<string, int|string>> $components
     */
    private function bundle(array $components, int $percentBp, bool $permanent): int
    {
        return $this->app->container()->get(BundleService::class)->save(null, [
            'name' => 'Bundle', 'description' => null, 'components' => $components, 'discount_type' => 'percent', 'discount_value' => $percentBp,
            'currency' => null, 'permanent' => $permanent, 'starts_at' => null, 'ends_at' => null, 'is_active' => true,
        ], 1);
    }

    private function inGroup(User $user, int $discountBp): User
    {
        $group = $this->db->insert('nx_customer_groups', ['name' => 'G' . random_int(1, 99999), 'discount_bp' => $discountBp, 'can_order' => 1, 'can_manage_services' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->db->update('nx_users', ['customer_group_id' => $group], ['id' => $user->id]);

        return $this->app->container()->get(UserRepository::class)->find($user->id) ?? $user;
    }

    private function cartTotal(): int
    {
        self::assertSame(1, preg_match('/name="total" value="(\d+)"/', $this->get('/cart')->body(), $match), 'The cart can be ordered.');

        return (int) $match[1];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkout(User $customer): array
    {
        $this->post('/cart/checkout', ['accept_terms' => '1', 'start_immediately' => '1', 'total' => (string) $this->cartTotal()]);

        return (array) $this->db->fetchOne('SELECT * FROM nx_orders WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$customer->id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(int $orderId): array
    {
        return $this->db->fetchAll('SELECT * FROM nx_order_items WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    private function pay(int $invoiceId): void
    {
        $total = (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$invoiceId]);
        self::assertTrue($this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-' . $invoiceId, $invoiceId, $total, 'EUR')->isSuccessful());
    }

    /**
     * Pays and fulfils an order; returns its services (ID => row) in item order.
     *
     * @param array<string, mixed> $order
     * @return list<array<string, mixed>>
     */
    private function payAndFulfil(array $order): array
    {
        $this->pay((int) $this->db->fetchValue('SELECT id FROM nx_invoices WHERE order_id = ?', [$order['id']]));
        $this->app->container()->get(ProvisioningService::class)->fulfilOrder((int) $order['id']);

        return $this->db->fetchAll('SELECT s.* FROM nx_services s JOIN nx_order_items i ON i.id = s.order_item_id WHERE i.order_id = ? ORDER BY i.id', [$order['id']]);
    }

    private function renewalNet(int $serviceId): int
    {
        $service = $this->app->container()->get(ServiceRepository::class)->find($serviceId);
        self::assertNotNull($service);
        $invoice = $this->app->container()->get(InvoiceService::class)->createRenewal($service);
        self::assertNotNull($invoice);

        return (int) $this->db->fetchValue('SELECT subtotal FROM nx_invoices WHERE id = ?', [$invoice]);
    }

    public function testDomainFirstYearPriceWithACouponNeverGoesNegative(): void
    {
        $dedicated = $this->product('dedicated', 'dedi-neg', 2000, []);
        $domain = $this->product('domain', 'de-neg', 1500, ['tld' => 'de', 'register_price' => '1.00'], ['billing_cycle' => 'annually']);
        $this->coupon('WELCOME50', 5000);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => 'dedi1']);
        $this->post('/cart/items', ['product_id' => (string) $domain, 'domain' => 'example.de']);
        $this->post('/cart/coupon', ['coupon' => 'WELCOME50']);

        // The coupon is half of what the first year costs (1.00), not of the renewal price (15.00).
        $order = $this->checkout($customer);
        $items = $this->items((int) $order['id']);
        self::assertSame([[2000, 1000, 0], [1500, 1400 + 50, 0]], array_map(static fn (array $i): array => [(int) $i['unit_price'], (int) $i['discount'], (int) $i['recurring_discount']], $items));
        self::assertSame([3500, 2450, 1050, 1250], [(int) $order['subtotal'], (int) $order['discount'], (int) $order['coupon_discount'], (int) $order['total']], '10.00 + 0.50 net plus VAT.');
        $invoice = (int) $this->db->fetchValue('SELECT id FROM nx_invoices WHERE order_id = ?', [$order['id']]);
        self::assertSame([1000, 50], array_map('intval', array_column($this->db->fetchAll('SELECT unit_amount FROM nx_invoice_items WHERE invoice_id = ? ORDER BY id', [$invoice]), 'unit_amount')));
        self::assertSame(1050, (int) $this->db->fetchValue('SELECT discount FROM nx_coupon_redemptions WHERE order_id = ?', [$order['id']]));

        // The order page shows the same price as the order.
        $quote = $this->app->container()->get(OrderService::class)->quote($this->app->container()->get(ProductRepository::class)->find($domain) ?? [], null, $customer, 'WELCOME50');
        self::assertSame([1400, 50, 50, 60], [$quote['first_discount'], $quote['coupon_discount'], $quote['net'], $quote['total']]);
    }

    public function testCreditCannotPayInvoicesOfZeroOrLess(): void
    {
        $domain = $this->product('domain', 'de-credit', 1500, ['tld' => 'de', 'register_price' => '1.00'], ['billing_cycle' => 'annually']);
        $this->coupon('WELCOME50', 5000);
        $this->app->container()->get(SettingsRepository::class)->set('payments.credit.enabled', true);
        $customer = $this->createUser();
        $users = $this->app->container()->get(UserRepository::class);
        $gateway = $this->app->container()->get(CreditGateway::class);
        $credit = $this->app->container()->get(CreditService::class);

        // The registration with the coupon costs 0.60 – a positive amount, paid only with enough credit.
        $result = $this->app->container()->get(OrderService::class)->place($customer, $domain, ['domain' => 'example.de'], '127.0.0.1', 'WELCOME50');
        $invoice = (array) $this->db->fetchOne('SELECT * FROM nx_invoices WHERE id = ?', [$result['invoice_id']]);
        self::assertSame(60, (int) $invoice['total']);
        $user = $users->find($customer->id) ?? $customer;
        self::assertFalse($gateway->isAvailableFor($invoice, $user));
        $outcome = $gateway->start($invoice, $user, '/r', '/c');
        self::assertFalse(is_string($outcome) || $outcome->isSuccessful());
        self::assertSame([0, 'unpaid', 'pending'], [$credit->balance($customer->id), $this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$result['invoice_id']]), $this->db->fetchValue('SELECT status FROM nx_orders WHERE id = ?', [$result['order_id']])]);
        $credit->adjust($customer->id, 60, 'Top-up');
        $outcome = $gateway->start($invoice, $user, '/r', '/c');
        self::assertTrue(!is_string($outcome) && $outcome->isSuccessful());
        self::assertSame([0, 'paid'], [$credit->balance($customer->id), $this->db->fetchValue('SELECT status FROM nx_orders WHERE id = ?', [$result['order_id']])]);

        // An invoice with a negative or zero total (e.g. old data) is paid by no gateway and adds no credit.
        foreach ([-773, 0] as $total) {
            $id = $this->db->insert('nx_invoices', [
                'number' => 'LEGACY' . ($total + 1000), 'user_id' => $customer->id, 'type' => 'order', 'status' => 'unpaid', 'currency' => 'EUR', 'subtotal' => $total, 'tax' => 0, 'total' => $total,
                'due_at' => '2026-07-08 00:00:00', 'created_at' => '2026-07-01 12:00:00', 'updated_at' => '2026-07-01 12:00:00',
            ]);
            $row = (array) $this->db->fetchOne('SELECT * FROM nx_invoices WHERE id = ?', [$id]);
            self::assertFalse($gateway->isAvailableFor($row, $user), (string) $total);
            $outcome = $gateway->start($row, $user, '/r', '/c');
            self::assertFalse(is_string($outcome) || $outcome->isSuccessful(), (string) $total);
            self::assertSame([], $this->app->container()->get(GatewayRegistry::class)->availableFor($row, $user), (string) $total);
            self::assertFalse($this->app->container()->get(PaymentService::class)->recordPayment('credit', 'credit-invoice-' . $id, $id, $total, 'EUR')->isSuccessful(), (string) $total);
            self::assertSame(['unpaid', 0], [$this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$id]), $credit->balance($customer->id)], (string) $total);
        }
        self::assertGreaterThan(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_payment_events WHERE event_type = 'payment.invalid_amount'"));

        // Invoices with negative lines or totals are never created.
        foreach ([[[['unit_amount' => -100, 'total' => -100]], -100], [[['unit_amount' => 100, 'total' => 100]], -1]] as [$lines, $sum]) {
            try {
                $this->app->container()->get(InvoiceRepository::class)->create(['number' => 'NEG', 'user_id' => $customer->id, 'type' => 'order', 'status' => 'unpaid', 'currency' => 'EUR', 'subtotal' => $sum, 'tax' => 0, 'total' => $sum, 'due_at' => '2026-07-08 00:00:00'], array_map(static fn (array $l): array => $l + ['description' => 'X', 'quantity' => 1, 'tax_rate_bp' => 0], $lines));
                self::fail('A negative invoice was created.');
            } catch (\DomainException) {
                self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_invoices WHERE number = 'NEG'"));
            }
        }
    }

    public function testFreeRenewalsIssuedAgainAreSettledAsFree(): void
    {
        $free = $this->product('teamspeak', 'ts-free', 0, ['slots' => 5]);
        $customer = $this->createUser();
        $result = $this->app->container()->get(OrderService::class)->place($customer, $free, ['server_name' => 'Free'], '127.0.0.1');
        self::assertTrue($result['paid'], 'Free orders are settled at once.');
        $this->app->container()->get(ProvisioningService::class)->fulfilOrder($result['order_id']);
        $serviceId = (int) $this->db->fetchValue('SELECT id FROM nx_services WHERE user_id = ?', [$customer->id]);
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $serviceId]);

        // A renewal of 0 issued outside the renewal task (e.g. again after an add-on cancellation) is settled by it.
        $this->clock()->freeze(new DateTimeImmutable('2026-07-28 12:00:00'));
        $service = $this->app->container()->get(ServiceRepository::class)->find($serviceId);
        self::assertNotNull($service);
        $invoice = (int) $this->app->container()->get(InvoiceService::class)->createRenewal($service);
        self::assertSame('unpaid', $this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$invoice]));
        $this->app->container()->get(Scheduler::class)->createRenewalInvoices();
        self::assertSame(['paid', 'free'], [$this->db->fetchValue('SELECT status FROM nx_invoices WHERE id = ?', [$invoice]), $this->db->fetchValue('SELECT gateway FROM nx_transactions WHERE invoice_id = ?', [$invoice])]);
        self::assertSame('2026-09-01 12:00:00', $this->db->fetchValue('SELECT next_due_at FROM nx_services WHERE id = ?', [$serviceId]));
    }

    public function testCouponOfTheFirstPaymentIsAShareOfWhatIsLeftAfterAFirstPeriodSale(): void
    {
        $id = $this->product('teamspeak', 'ts-sale', 1000, ['slots' => 32]);
        $this->sale(5000, false);
        $this->coupon('HALF', 5000);
        $this->coupon('ALWAYS', 5000, 'forever');
        $customer = $this->createUser();
        $orders = $this->app->container()->get(OrderService::class);
        $product = $this->app->container()->get(ProductRepository::class)->find($id) ?? [];

        // 10.00 − 5.00 first-period sale − 50 % of the remaining 5.00 = 2.50 (not free).
        $quote = $orders->quote($product, null, $customer, 'HALF');
        self::assertSame([500, 250, 250], [$quote['first_promo'], $quote['coupon_discount'], $quote['net']]);
        $result = $orders->place($customer, $id, ['server_name' => 'Once'], '127.0.0.1', 'HALF');
        $item = $this->items($result['order_id'])[0];
        self::assertSame([750, 0], [(int) $item['discount'], (int) $item['recurring_discount']]);
        self::assertSame(250 + 48, (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$result['invoice_id']]));

        // A coupon for every period: half of the rest now, half of the price on renewals.
        $result = $orders->place($customer, $id, ['server_name' => 'Forever'], '127.0.0.1', 'ALWAYS');
        $item = $this->items($result['order_id'])[0];
        self::assertSame([750, 500], [(int) $item['discount'], (int) $item['recurring_discount']]);
        self::assertSame([250, 500], [$orders->quote($product, null, $customer, 'ALWAYS')['coupon_discount'], $orders->quote($product, null, $customer, 'ALWAYS')['coupon_recurring']]);
    }

    public function testFirstPeriodBundleKeepsAPermanentPromotionForTheRenewals(): void
    {
        $dedicated = $this->product('dedicated', 'dedi-bundle', 10000, [], ['promo_bp' => 3000, 'promo_ends_at' => '2026-12-31 00:00:00']);
        $teamspeak = $this->product('teamspeak', 'ts-bundle', 1000, ['slots' => 32]);
        $bundle = $this->bundle([['product_id' => $dedicated], ['product_id' => $teamspeak]], 4000, false);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => 'dedi1']);
        $this->post('/cart/items', ['product_id' => (string) $teamspeak, 'server_name' => 'Clan']);
        $page = $this->get('/cart')->body();
        self::assertStringContainsString('Bundle Bundle', $page);
        self::assertStringContainsString('also on renewals', $page, 'The promotion of the server stays.');

        // First period: 40 % (the bundle tops the 30 % promotion up); renewals: the 30 % promotion.
        $order = $this->checkout($customer);
        self::assertSame([$bundle, 1000 + 400], [(int) $order['bundle_id'], (int) $order['bundle_discount']]);
        $items = $this->items((int) $order['id']);
        self::assertSame(
            [[4000, 3000, 3000, 1000, $bundle], [400, 0, null, 400, $bundle]],
            array_map(static fn (array $i): array => [(int) $i['discount'], (int) $i['recurring_discount'], $i['promo_bp'] === null ? null : (int) $i['promo_bp'], (int) $i['bundle_discount'], (int) $i['bundle_id']], $items),
        );
        $services = $this->payAndFulfil($order);
        self::assertSame([7000, 1000], array_map(static fn (array $s): int => (int) $s['recurring_amount'], $services));
        self::assertSame(7000, $this->renewalNet((int) $services[0]['id']), 'The renewal keeps the promotion.');

        // A permanent sale stays as well (with its ID), the bundle tops it up in the first period.
        $this->db->update('nx_products', ['promo_bp' => null, 'promo_ends_at' => null], ['id' => $dedicated]);
        $sale = $this->sale(2000, true);
        $other = $this->createUser();
        $this->actingAs($other);
        $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => 'dedi2']);
        $this->post('/cart/items', ['product_id' => (string) $teamspeak, 'server_name' => 'Two']);
        $order = $this->checkout($other);
        self::assertSame(
            [[4000, 2000, $sale, 2000], [400, 200, $sale, 200]],
            array_map(static fn (array $i): array => [(int) $i['discount'], (int) $i['recurring_discount'], $i['sale_id'] === null ? null : (int) $i['sale_id'], (int) $i['bundle_discount']], $this->items((int) $order['id'])),
        );
        self::assertSame([8000, 800], array_map(static fn (array $s): int => (int) $s['recurring_amount'], $this->payAndFulfil($order)));
    }

    public function testAddonKeysNamingTheSameAddonAreAddedUpBeforeTheMaximumIsChecked(): void
    {
        $lxc = $this->product('lxc', 'lxc-keys', 1000, ['ostemplate' => 'local:vztmpl/debian-12.tar.zst', 'storage' => 'local-lvm', 'bridge' => 'vmbr0', 'cores' => 1, 'memory_mb' => 1024, 'disk_gb' => 10]);
        $ipv4 = $this->app->container()->get(AddonRepository::class)->save(null, ['name' => 'IPv4', 'description' => '', 'kind' => 'ipv4', 'price' => 300, 'setup_fee' => 0, 'currency' => 'EUR', 'tax_rate_bp' => 1900, 'max_quantity' => 2, 'product_ids' => [], 'categories' => ['lxc'], 'is_active' => true], 1);
        $customer = $this->createUser();
        $this->actingAs($customer);

        // "Buy now" and the cart: 1 + 1 + 1 under three spellings of the same ID is 3 > 2.
        $this->post('/store/lxc-keys', ['accept_terms' => '1', 'start_immediately' => '1', 'hostname' => 'host1', 'addons' => [(string) $ipv4 => '1', '0' . $ipv4 => '1', '00' . $ipv4 => '1']]);
        $this->post('/cart/items', ['product_id' => (string) $lxc, 'hostname' => 'host1', 'addons' => [(string) $ipv4 => '1', '0' . $ipv4 => '1', '00' . $ipv4 => '1']]);
        self::assertSame([0, 0, 0], [(int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders'), (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_order_items'), (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_cart_items')]);

        // Within the maximum: one add-on line with the sum.
        $result = $this->app->container()->get(OrderService::class)->place($customer, $lxc, ['hostname' => 'host2'], '127.0.0.1', null, null, [(string) $ipv4 => '1', '0' . $ipv4 => '1']);
        self::assertSame([[$ipv4, 2]], array_map(static fn (array $i): array => [(int) $i['addon_id'], (int) $i['quantity']], $this->db->fetchAll('SELECT addon_id, quantity FROM nx_order_items WHERE order_id = ? AND addon_id IS NOT NULL', [$result['order_id']])));
        foreach ([['x' . $ipv4 => '1'], ['-' . $ipv4 => '1'], [(string) $ipv4 => '-1']] as $addons) {
            try {
                $this->app->container()->get(OrderService::class)->place($customer, $lxc, ['hostname' => 'host3'], '127.0.0.1', null, null, $addons);
                self::fail('Invalid add-on keys were accepted.');
            } catch (OrderException $exception) {
                self::assertSame('This add-on is not available for this product.', $exception->getMessage());
            }
        }
    }

    public function testTheSameCartItemsAreOrderedOnlyOnce(): void
    {
        $dedicated = $this->product('dedicated', 'dedi-twice', 2000, [], ['stock' => 5]);
        $this->coupon('TWICE', 1000);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => 'dedi1']);
        $this->post('/cart/coupon', ['coupon' => 'TWICE']);
        $carts = $this->app->container()->get(CartService::class);
        $orders = $this->app->container()->get(OrderService::class);
        $user = $this->app->container()->get(UserRepository::class)->find($customer->id) ?? $customer;

        // Two requests (double click, two tabs) read the cart before either of them ordered.
        $items = $carts->items($customer->id);
        $ids = array_map(static fn (array $item): int => $item['id'], $items);
        $list = array_map(static fn (array $item): array => ['product_id' => $item['product_id'], 'input' => $item['input'], 'cycle' => $item['billing_cycle'], 'addons' => $item['addons']], $items);
        $orders->checkout($user, $list, '127.0.0.1', 'TWICE', fn () => $carts->clear($customer->id, $ids), 2142);
        $this->asOutermostTransaction(function () use ($orders, $carts, $user, $list, $ids, $customer): void {
            try {
                $orders->checkout($user, $list, '127.0.0.1', 'TWICE', fn () => $carts->clear($customer->id, $ids), 2142);
                self::fail('The cart was ordered twice.');
            } catch (OrderException $exception) {
                self::assertSame('Your cart has changed in the meantime. Please check it and order again.', $exception->getMessage());

                throw $exception;
            }
        });
        self::assertSame(
            [1, 1, 4, 1, 1],
            [
                (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]),
                (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_invoices WHERE user_id = ?', [$customer->id]),
                (int) $this->db->fetchValue('SELECT stock FROM nx_products WHERE id = ?', [$dedicated]),
                (int) $this->db->fetchValue("SELECT uses FROM nx_coupons WHERE code = 'TWICE'"),
                (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_coupon_redemptions'),
            ],
            'One order, one invoice, one unit of stock and one coupon use.',
        );

        // An item removed in another tab: the checkout of the old list is refused as a whole.
        $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => 'dedi2']);
        $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => 'dedi3']);
        $items = $carts->items($customer->id);
        $ids = array_map(static fn (array $item): int => $item['id'], $items);
        $list = array_map(static fn (array $item): array => ['product_id' => $item['product_id'], 'input' => $item['input'], 'cycle' => $item['billing_cycle'], 'addons' => $item['addons']], $items);
        $carts->remove($customer->id, $ids[1]);
        $this->asOutermostTransaction(fn () => $orders->checkout($user, $list, '127.0.0.1', null, fn () => $carts->clear($customer->id, $ids)));
        self::assertSame([1, 4, 1], [(int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]), (int) $this->db->fetchValue('SELECT stock FROM nx_products WHERE id = ?', [$dedicated]), $carts->count($customer->id)]);
    }

    /**
     * Runs an order as the outermost transaction would in production: the
     * test wraps everything in one transaction, so a failed order is rolled
     * back to a savepoint here. The callback must fail with an OrderException.
     */
    private function asOutermostTransaction(callable $callback): void
    {
        $this->db->run('SAVEPOINT order_attempt');
        try {
            $callback();
            self::fail('The order was placed.');
        } catch (OrderException) {
            $this->db->run('ROLLBACK TO SAVEPOINT order_attempt');
        }
    }

    public function testPermanentBundleDiscountEndsAtTheNextRenewalAfterAnotherServiceOfTheBundleEnded(): void
    {
        $dedicated = $this->product('dedicated', 'dedi-partner', 2000, [], ['billing_cycles' => ['annually' => 0]]);
        $domain = $this->product('domain', 'domain-partner', 1200, ['tld' => 'de'], ['billing_cycle' => 'annually']);
        $this->bundle([['product_id' => $dedicated], ['category' => 'domain']], 1000, true);
        $customer = $this->inGroup($this->createUser(), 1000);
        $this->actingAs($customer);
        $order = function (string $name) use ($customer, $dedicated, $domain): array {
            $this->post('/cart/items', ['product_id' => (string) $dedicated, 'hostname' => $name]);
            $this->post('/cart/items', ['product_id' => (string) $domain, 'domain' => $name . '.de']);

            return $this->checkout($customer);
        };

        // Server: 20.00 − 2.00 bundle − 1.62 group = 16.20; without the bundle 20.00 − 2.00 group = 18.00.
        $first = $order('one');
        self::assertSame([[200, 200 + 180, 180], [120, 120 + 108, 108]], array_map(static fn (array $i): array => [(int) $i['bundle_discount'], (int) $i['recurring_discount'], (int) $i['bundle_recurring']], $this->items((int) $first['id'])));
        $services = $this->payAndFulfil($first);
        self::assertSame([[1620, 180], [972, 108]], array_map(static fn (array $s): array => [(int) $s['recurring_amount'], (int) $s['bundle_discount']], $services));
        [$server, $name] = [(int) $services[0]['id'], (int) $services[1]['id']];

        // Both run: the renewal keeps the bundle.
        $this->clock()->freeze(new DateTimeImmutable('2026-07-28 12:00:00'));
        self::assertSame(1620, $this->renewalNet($server));

        // The server ends: the domain renews without the bundle (12.00 − 1.20 group = 10.80).
        $this->db->update('nx_services', ['status' => 'terminated', 'terminated_at' => '2026-08-15 00:00:00'], ['id' => $server]);
        $this->clock()->freeze(new DateTimeImmutable('2027-06-28 12:00:00'));
        self::assertSame(1080, $this->renewalNet($name));
        self::assertSame([1080, 0], array_map('intval', array_values((array) $this->db->fetchOne('SELECT recurring_amount, bundle_discount FROM nx_services WHERE id = ?', [$name]))));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.bundle_ended' AND target_id = ?", [(string) $name]));

        // A cancellation for a date up to the start of the next period counts as well. The server
        // switches to annual billing: the bundle part is scaled with the price (16.20 → 194.40, 1.80 → 21.60).
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 12:00:00'));
        $services = $this->payAndFulfil($order('two'));
        [$server, $name] = [(int) $services[0]['id'], (int) $services[1]['id']];
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $server]);
        $service = $this->app->container()->get(ServiceRepository::class)->find($server);
        self::assertNotNull($service);
        $this->app->container()->get(\Nebrix\Service\CycleChangeService::class)->request($service, 'annually', $customer->id, null);
        $this->db->update('nx_services', ['cancel_at' => '2026-08-01 12:00:00'], ['id' => $name]);
        $this->clock()->freeze(new DateTimeImmutable('2026-07-28 12:00:00'));
        self::assertSame(21600, $this->renewalNet($server), 'A year at 240.00 − 24.00 group, without the bundle.');
        self::assertSame(['annually', 21600, 0], array_values(array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, (array) $this->db->fetchOne('SELECT billing_cycle, recurring_amount, bundle_discount FROM nx_services WHERE id = ?', [$server]))));
    }

    public function testFirstPeriodOnlyDiscountsCanBeCappedToMonthsOfTheMonthlyPrice(): void
    {
        $id = $this->product('teamspeak', 'ts-cap', 1000, ['slots' => 32], ['billing_cycles' => ['annually' => 1500]]);
        $this->sale(5000, false);
        $this->coupon('ONCE10', 1000);
        $this->coupon('EVERY10', 1000, 'forever');
        $orders = $this->app->container()->get(OrderService::class);
        $product = $this->app->container()->get(ProductRepository::class)->find($id) ?? [];
        $customer = $this->createUser();
        $settings = $this->app->container()->get(SettingsRepository::class);

        // Without a cap: half of the annual price (102.00) in the first year – on the website as well (51.00 + VAT).
        self::assertSame(5100, $orders->quote($product, null, $customer, null, [], false, 'annually')['first_promo']);
        self::assertStringContainsString('€60.69', $this->get('/products/teamspeak')->body());

        // Capped at one month: at most 8.50 (102.00 / 12) off the first year, the "once" coupon included.
        $settings->set('orders.first_period_discount_cap_months', 1);
        $quote = $orders->quote($product, null, $customer, 'ONCE10', [], false, 'annually');
        self::assertSame([850, 0, 10200 - 850], [$quote['first_promo'], $quote['coupon_discount'], $quote['net']]);
        $result = $orders->place($customer, $id, ['server_name' => 'Year'], '127.0.0.1', 'ONCE10', 'annually');
        self::assertSame([850, 0], [(int) $this->items($result['order_id'])[0]['discount'], (int) $this->items($result['order_id'])[0]['recurring_discount']]);
        // The website shows the capped first price (93.50 + VAT), never a lower one than the order charges.
        $website = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('€111.27', $website);
        self::assertStringNotContainsString('€60.69', $website);

        // A coupon for every period is no first-period discount: not capped.
        $result = $orders->place($customer, $id, ['server_name' => 'Every'], '127.0.0.1', 'EVERY10', 'annually');
        self::assertSame([850 + 935, 1020], [(int) $this->items($result['order_id'])[0]['discount'], (int) $this->items($result['order_id'])[0]['recurring_discount']]);

        // Monthly: half a month is below the cap of one month.
        self::assertSame(500, $orders->quote($product, null, $customer, null, [], false, 'monthly')['first_promo']);

        // Permanent promotions are not capped.
        $this->db->run('UPDATE nx_sales SET permanent = 1');
        $quote = $orders->quote($product, null, $customer, null, [], false, 'annually');
        self::assertSame([5100, 0], [$quote['promo_discount'], $quote['first_promo']]);

        // The setting is on the admin settings page.
        $this->actingAs($this->createUser(\Nebrix\Auth\Role::ADMIN));
        self::assertStringContainsString('Cap first-period discounts at … months', $this->get('/admin/settings/general')->body());
    }
}
