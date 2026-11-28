<?php

declare(strict_types=1);

namespace Nebrix\Billing;

use Nebrix\Auth\User;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Mail\Mailer;
use Nebrix\Queue\JobQueue;
use Nebrix\Repository\UserRepository;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;
use RuntimeException;

/**
 * Invoices and what happens when they are paid.
 *
 * markPaid() only performs database changes inside the payment transaction
 * and queues idempotent jobs for remote work (provisioning, unsuspension),
 * so a payment is never lost because an integration is unavailable.
 */
class InvoiceService
{
    public const JOB_FULFIL_ORDER = 'order.fulfil';
    public const JOB_UNSUSPEND_SERVICE = 'service.unsuspend';
    public const JOB_APPLY_CHANGE = 'service.change';
    public const JOB_PROVISION_ADDON = 'addon.provision';

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly OrderRepository $orders,
        private readonly ServiceRepository $services,
        private readonly UserRepository $users,
        private readonly SequenceGenerator $sequences,
        private readonly CreditService $credit,
        private readonly JobQueue $jobs,
        private readonly Mailer $mailer,
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly \Nebrix\Billing\Tax\TaxService $taxes,
        private readonly \Nebrix\Repository\ProductRepository $products,
        private readonly Translator $translator,
        private readonly Coupons\CouponService $coupons,
        private readonly \Nebrix\Service\Addon\AddonRepository $addons,
        private readonly \Nebrix\Finance\GiftCards\GiftCardService $giftCards,
        private readonly \Nebrix\Audit\AuditLogger $audit,
        private readonly FraudCheck $fraud,
    ) {
    }

    /**
     * Tax columns of an invoice for the customer (category, note, country).
     *
     * @return array{tax_category: string, tax_note: string|null, tax_country: string|null}
     */
    private function taxColumns(\Nebrix\Billing\Tax\TaxDecision $decision): array
    {
        return ['tax_category' => $decision->category, 'tax_note' => $decision->note, 'tax_country' => $decision->country];
    }

    public function nextNumber(string $kind): string
    {
        $year = $this->clock->now()->format('Y');
        $prefix = match ($kind) {
            'order' => $this->settings->string('billing.order_prefix'),
            'credit_note' => $this->settings->string('billing.credit_note_prefix'),
            default => $this->settings->string('billing.invoice_prefix'),
        };

        return sprintf('%s%s-%06d', $prefix, $year, $this->sequences->next($kind . ':' . $year));
    }

    /** Language of texts stored for the customer (invoice lines). */
    private function language(?User $user): string
    {
        return (string) ($user?->attribute('language') ?? 'en') ?: 'en';
    }

    /**
     * @return array<string, mixed>
     */
    public function billingSnapshot(User $user): array
    {
        $a = $user->attributes;

        return [
            'name' => $user->displayName(),
            'company' => $a['company'] ?? null,
            'vat_id' => $a['vat_id'] ?? null,
            'vat_id_verified' => $this->taxes->vatIdStatus($user) === 'verified',
            'address_line1' => $a['address_line1'] ?? null,
            'address_line2' => $a['address_line2'] ?? null,
            'postcode' => $a['postcode'] ?? null,
            'city' => $a['city'] ?? null,
            'country' => $a['country'] ?? null,
            'email' => $user->email,
        ];
    }

    /**
     * Creates the invoice for a new order (called inside the order transaction).
     */
    public function createForOrder(int $orderId, User $user): int
    {
        $order = $this->orders->find($orderId) ?? throw new RuntimeException('Order not found.');
        $items = [];
        $subtotal = 0;
        $tax = 0;
        foreach ($this->orders->items($orderId) as $item) {
            $net = (int) $item['unit_price'] + (int) $item['setup_fee'] - (int) $item['discount'];
            $subtotal += $net;
            $tax += Money::tax($net, (int) $item['tax_rate_bp']);
            $items[] = [
                'order_item_id' => (int) $item['id'],
                'description' => (string) $item['description'],
                'quantity' => 1,
                'unit_amount' => $net,
                'tax_rate_bp' => (int) $item['tax_rate_bp'],
                'total' => $net,
            ];
        }

        $id = $this->invoices->create([
            'number' => $this->nextNumber('invoice'),
            'user_id' => $user->id,
            'order_id' => $orderId,
            'type' => InvoiceRepository::TYPE_ORDER,
            'status' => InvoiceRepository::STATUS_UNPAID,
            'currency' => (string) $order['currency'],
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $subtotal + $tax,
            ...$this->taxColumns($this->taxes->decide($user)),
            'billing_details' => json_encode($this->billingSnapshot($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'due_at' => $this->clock->now()->modify(sprintf('+%d days', max(0, $this->settings->int('billing.invoice_due_days'))))->format('Y-m-d H:i:s'),
        ], $items);

        return $id;
    }

    /**
     * Creates a renewal invoice for a recurring service unless one is open.
     */
    public function createRenewal(Service $service): ?int
    {
        if (!BillingCycle::isRecurring($service->billingCycle) || $service->nextDueAt === null) {
            return null;
        }

        return $this->db->transaction(function () use ($service): ?int {
            // Lock the service row so two scheduler runs cannot create two invoices.
            $this->db->fetchValue('SELECT `id` FROM `nx_services` WHERE `id` = ? FOR UPDATE', [$service->id]);
            if ($this->invoices->openRenewalFor($service->id) !== null) {
                return null;
            }
            // The billing cycle the customer chose for the next term starts with this renewal.
            $service = $this->applyCycleChange($service);
            // A permanent bundle discount ends once another service of the bundle has ended.
            $service = $this->endBrokenBundle($service);
            // An upgrade still waiting for payment was priced up to the old due date only. It is
            // withdrawn, so a renewal at the old price can never extend the larger package; the
            // customer requests it again after the renewal (priced for the new period).
            $pendingUpgrade = $this->db->fetchOne(
                "SELECT c.`id`, c.`invoice_id` FROM `nx_service_changes` c JOIN `nx_invoices` i ON i.`id` = c.`invoice_id`
                  WHERE c.`service_id` = ? AND c.`status` = 'pending_payment' AND i.`status` = 'unpaid' FOR UPDATE",
                [$service->id],
            );
            if ($pendingUpgrade !== null) {
                $this->cancel((int) $pendingUpgrade['invoice_id']);
                $this->db->update('nx_service_changes', ['error' => 'A renewal invoice was issued before the upgrade was paid; please request the upgrade again.'], ['id' => $pendingUpgrade['id']]);
            }
            // Likewise an add-on whose booking invoice is unpaid: it was priced up to the old due date only.
            foreach ($this->db->fetchAll(
                "SELECT a.`invoice_id` FROM `nx_service_addons` a JOIN `nx_invoices` i ON i.`id` = a.`invoice_id`
                  WHERE a.`service_id` = ? AND a.`status` = 'pending_payment' AND i.`status` = 'unpaid' FOR UPDATE",
                [$service->id],
            ) as $booking) {
                $this->cancel((int) $booking['invoice_id']);
            }

            $user = $this->users->find($service->userId) ?? throw new RuntimeException('Customer not found.');
            $periodStart = new \DateTimeImmutable($service->nextDueAt, new \DateTimeZone('UTC'));
            $periodEnd = BillingCycle::advance($periodStart, $service->billingCycle);
            $net = $service->recurringAmount;
            // The tax treatment follows the customer's current status (e.g. a VAT ID
            // that became invalid). Services without a product (imported, manual)
            // keep their recorded rate.
            $decision = $this->taxes->decide($user);
            $product = $service->productId !== null ? $this->products->find($service->productId) : null;
            $taxRate = $product !== null ? $decision->rate((int) $product['tax_rate_bp']) : $service->taxRateBp;
            $tax = Money::tax($net, $taxRate);
            $language = $this->language($user);
            $lines = [[
                'service_id' => $service->id,
                'description' => $this->translator->translateTo($language, ':name – renewal :from to :to', [
                    'name' => $service->name,
                    'from' => Translator::date($language, $periodStart),
                    'to' => Translator::date($language, $periodEnd),
                ]),
                'quantity' => 1,
                'unit_amount' => $net,
                'tax_rate_bp' => $taxRate,
                'total' => $net,
                'period_start' => $periodStart->format('Y-m-d H:i:s'),
                'period_end' => $periodEnd->format('Y-m-d H:i:s'),
            ]];
            // Booked add-ons: one line each, taxed with their own rate.
            foreach ($this->addons->renewable($service->id, $periodStart->format('Y-m-d H:i:s')) as $addon) {
                $addonNet = max(0, (int) $addon['recurring_amount']);
                $addonRate = $decision->rate((int) $addon['tax_rate_bp']);
                $net += $addonNet;
                $tax += Money::tax($addonNet, $addonRate);
                $lines[] = [
                    'service_id' => $service->id,
                    'description' => mb_substr($this->translator->translateTo($language, 'Add-on :name × :quantity – :from to :to', [
                        'name' => (string) $addon['name'],
                        'quantity' => (string) $addon['quantity'],
                        'from' => Translator::date($language, $periodStart),
                        'to' => Translator::date($language, $periodEnd),
                    ]), 0, 255),
                    'quantity' => 1,
                    'unit_amount' => $addonNet,
                    'tax_rate_bp' => $addonRate,
                    'total' => $addonNet,
                    'period_start' => $periodStart->format('Y-m-d H:i:s'),
                    'period_end' => $periodEnd->format('Y-m-d H:i:s'),
                ];
            }

            $id = $this->invoices->create([
                'number' => $this->nextNumber('invoice'),
                'user_id' => $user->id,
                'service_id' => $service->id,
                'type' => InvoiceRepository::TYPE_RENEWAL,
                'status' => InvoiceRepository::STATUS_UNPAID,
                'currency' => $service->currency,
                'subtotal' => $net,
                'tax' => $tax,
                'total' => $net + $tax,
                ...($product !== null ? $this->taxColumns($decision) : ['tax_category' => $taxRate > 0 ? 'S' : null, 'tax_note' => null, 'tax_country' => $decision->country]),
                'billing_details' => json_encode($this->billingSnapshot($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'due_at' => $service->nextDueAt,
            ], $lines);

            $invoice = $this->invoices->find($id);
            if ($net + $tax === 0) {
                return $id; // free renewal: settled by the caller, no payment reminder
            }
            $this->mailer->queue($user->email, $user->displayName(), 'service_expiring', [
                'name' => $user->displayName(),
                'service_name' => $service->name,
                'due_date' => Translator::date($this->language($user), $periodStart),
                'invoice_url' => $this->url('/invoices/' . $id),
            ], null, [], $id);

            return $invoice !== null ? (int) $invoice['id'] : null;
        });
    }

    /**
     * Applies a billing cycle the customer chose for the next term (inside
     * the renewal transaction, service row locked): the service and its
     * add-ons are billed in the new cycle from this renewal on.
     */
    private function applyCycleChange(Service $service): Service
    {
        $row = $this->db->fetchOne('SELECT `billing_cycle`, `recurring_amount`, `bundle_discount`, `next_billing_cycle`, `next_recurring_amount` FROM `nx_services` WHERE `id` = ?', [$service->id]);
        $next = (string) ($row['next_billing_cycle'] ?? '');
        if ($row === null || $next === '' || $next === $row['billing_cycle'] || !BillingCycle::isRecurring($next) || $row['next_recurring_amount'] === null) {
            return $service;
        }
        $from = BillingCycle::months((string) $row['billing_cycle']);
        $to = BillingCycle::months($next);
        $old = (int) $row['recurring_amount'];
        $new = max(0, (int) $row['next_recurring_amount']);
        $this->services->update($service->id, [
            'billing_cycle' => $next,
            'recurring_amount' => $new,
            // The new price keeps every discount in proportion, the bundle's part as well.
            'bundle_discount' => $old > 0 ? intdiv((int) $row['bundle_discount'] * $new * 2 + $old, 2 * $old) : 0,
            'next_billing_cycle' => null,
            'next_recurring_amount' => null,
        ]);
        // Add-ons cost a monthly price: their amount follows the length of the new cycle.
        if ($from > 0) {
            foreach ($this->addons->forService($service->id) as $addon) {
                $this->addons->update((int) $addon['id'], ['recurring_amount' => intdiv((int) $addon['recurring_amount'] * $to * 2 + $from, 2 * $from)]);
            }
        }

        return $this->services->find($service->id) ?? $service;
    }

    /**
     * Ends the discount of a permanent bundle (inside the renewal
     * transaction, service row locked): the bundle lasts as long as all of
     * its services. When another service of the same order and bundle has
     * ended – terminated, cancelled, or cancelled for a date up to the start
     * of this period – the renewal price rises by the bundle's part of the
     * discount (stored with the order item and the service), from this
     * renewal on. Services without a recorded bundle part keep their price.
     */
    private function endBrokenBundle(Service $service): Service
    {
        $row = $this->db->fetchOne('SELECT `bundle_discount`, `order_item_id`, `next_due_at` FROM `nx_services` WHERE `id` = ?', [$service->id]);
        if ($row === null || (int) $row['bundle_discount'] <= 0 || $row['order_item_id'] === null || $row['next_due_at'] === null) {
            return $service;
        }
        $item = $this->db->fetchOne('SELECT `id`, `order_id`, `bundle_id` FROM `nx_order_items` WHERE `id` = ?', [(int) $row['order_item_id']]);
        if ($item === null || $item['bundle_id'] === null) {
            return $service;
        }
        $partners = $this->db->fetchAll(
            'SELECT oi.`id`, s.`status`, s.`cancel_at` FROM `nx_order_items` oi LEFT JOIN `nx_services` s ON s.`order_item_id` = oi.`id`
              WHERE oi.`order_id` = ? AND oi.`bundle_id` = ? AND oi.`id` <> ? AND oi.`product_id` IS NOT NULL',
            [(int) $item['order_id'], (int) $item['bundle_id'], (int) $item['id']],
        );
        $ended = null;
        foreach ($partners as $partner) {
            if ($partner['status'] === null
                || in_array($partner['status'], [Service::STATUS_TERMINATED, Service::STATUS_CANCELLED], true)
                || ($partner['cancel_at'] !== null && (string) $partner['cancel_at'] <= (string) $row['next_due_at'])) {
                $ended = (int) $partner['id'];
                break;
            }
        }
        if ($ended === null) {
            return $service;
        }
        $this->services->update($service->id, [
            'recurring_amount' => $service->recurringAmount + (int) $row['bundle_discount'],
            'bundle_discount' => 0,
        ]);
        $this->audit->log(null, 'service.bundle_ended', 'service', $service->id, ['bundle' => (int) $item['bundle_id'], 'ended_item' => $ended, 'recurring_before' => $service->recurringAmount, 'bundle_discount' => (int) $row['bundle_discount']]);

        return $this->services->find($service->id) ?? $service;
    }

    /**
     * Invoice for an add-on booked for a running service: the prorated
     * price up to the end of the paid term and the setup fee. The add-on is
     * set up when it is paid.
     *
     * @param array<string, mixed> $addon catalog entry
     * @param int $net prorated net amount for the rest of the term
     * @param int $setupFee net setup fee
     */
    public function createAddon(Service $service, User $user, array $addon, int $quantity, int $net, int $setupFee, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd): int
    {
        return $this->db->transaction(function () use ($service, $user, $addon, $quantity, $net, $setupFee, $periodStart, $periodEnd): int {
            $decision = $this->taxes->decide($user);
            $rate = $decision->rate((int) $addon['tax_rate_bp']);
            $language = $this->language($user);
            $lines = [[
                'service_id' => $service->id,
                'description' => mb_substr($this->translator->translateTo($language, 'Add-on :name × :quantity for :service (:from to :to)', [
                    'name' => (string) $addon['name'],
                    'quantity' => (string) $quantity,
                    'service' => $service->name,
                    'from' => Translator::date($language, $periodStart),
                    'to' => Translator::date($language, $periodEnd),
                ]), 0, 255),
                'quantity' => 1,
                'unit_amount' => $net,
                'tax_rate_bp' => $rate,
                'total' => $net,
                'period_start' => $periodStart->format('Y-m-d H:i:s'),
                'period_end' => $periodEnd->format('Y-m-d H:i:s'),
            ]];
            if ($setupFee > 0) {
                $lines[] = [
                    'service_id' => $service->id,
                    'description' => mb_substr($this->translator->translateTo($language, 'Setup fee: :name', ['name' => (string) $addon['name']]), 0, 255),
                    'quantity' => 1,
                    'unit_amount' => $setupFee,
                    'tax_rate_bp' => $rate,
                    'total' => $setupFee,
                ];
            }
            $subtotal = $net + $setupFee;
            $tax = Money::tax($net, $rate) + Money::tax($setupFee, $rate);
            $id = $this->invoices->create([
                'number' => $this->nextNumber('invoice'),
                'user_id' => $user->id,
                'service_id' => $service->id,
                'type' => InvoiceRepository::TYPE_ADDON,
                'status' => InvoiceRepository::STATUS_UNPAID,
                'currency' => $service->currency,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $subtotal + $tax,
                ...$this->taxColumns($decision),
                'billing_details' => json_encode($this->billingSnapshot($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'due_at' => $this->clock->now()->modify(sprintf('+%d days', max(0, $this->settings->int('billing.invoice_due_days'))))->format('Y-m-d H:i:s'),
            ], $lines);
            if ($subtotal + $tax > 0) {
                $invoice = $this->invoices->find($id);
                $this->mailer->queue($user->email, $user->displayName(), 'invoice_created', [
                    'name' => $user->displayName(),
                    'invoice_number' => (string) ($invoice['number'] ?? ''),
                    'invoice_total' => Money::format($subtotal + $tax, $service->currency, $language),
                    'due_date' => Translator::date($language, new \DateTimeImmutable((string) ($invoice['due_at'] ?? 'now'), new \DateTimeZone('UTC'))),
                    'invoice_url' => $this->url('/invoices/' . $id),
                ], null, [], $id);
            }

            return $id;
        });
    }

    /**
     * Credit top-up invoice (the "charge balance" function of the legacy panel).
     */
    /**
     * Invoice for an upgrade: the prorated difference for the rest of the
     * paid period. The package changes when it is paid.
     *
     * @param array<string, mixed> $product target product
     */
    public function createUpgrade(Service $service, User $user, array $product, int $net, string $description, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd): int
    {
        return $this->db->transaction(function () use ($service, $user, $product, $net, $description, $periodStart, $periodEnd): int {
            $decision = $this->taxes->decide($user);
            $taxRate = $decision->rate((int) $product['tax_rate_bp']);
            $tax = Money::tax($net, $taxRate);
            $id = $this->invoices->create([
                'number' => $this->nextNumber('invoice'),
                'user_id' => $user->id,
                'service_id' => $service->id,
                'type' => InvoiceRepository::TYPE_UPGRADE,
                'status' => InvoiceRepository::STATUS_UNPAID,
                'currency' => $service->currency,
                'subtotal' => $net,
                'tax' => $tax,
                'total' => $net + $tax,
                ...$this->taxColumns($decision),
                'billing_details' => json_encode($this->billingSnapshot($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'due_at' => $this->clock->now()->modify(sprintf('+%d days', max(0, $this->settings->int('billing.invoice_due_days'))))->format('Y-m-d H:i:s'),
            ], [[
                'service_id' => $service->id,
                'description' => mb_substr($description, 0, 255),
                'quantity' => 1,
                'unit_amount' => $net,
                'tax_rate_bp' => $taxRate,
                'total' => $net,
                'period_start' => $periodStart->format('Y-m-d H:i:s'),
                'period_end' => $periodEnd->format('Y-m-d H:i:s'),
            ]]);
            $invoice = $this->invoices->find($id);
            $this->mailer->queue($user->email, $user->displayName(), 'invoice_created', [
                'name' => $user->displayName(),
                'invoice_number' => (string) ($invoice['number'] ?? ''),
                'invoice_total' => Money::format($net + $tax, $service->currency, $this->language($user)),
                'due_date' => Translator::date($this->language($user), new \DateTimeImmutable((string) ($invoice['due_at'] ?? 'now'), new \DateTimeZone('UTC'))),
                'invoice_url' => $this->url('/invoices/' . $id),
            ], null, [], $id);

            return $id;
        });
    }

    public function createCreditTopUp(User $user, int $amount, string $currency): int
    {
        return $this->db->transaction(function () use ($user, $amount, $currency): int {
            return $this->invoices->create([
                'number' => $this->nextNumber('invoice'),
                'user_id' => $user->id,
                'type' => InvoiceRepository::TYPE_CREDIT,
                'status' => InvoiceRepository::STATUS_UNPAID,
                'currency' => $currency,
                'subtotal' => $amount,
                'tax' => 0,
                'total' => $amount,
                'billing_details' => json_encode($this->billingSnapshot($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'due_at' => $this->clock->now()->modify('+7 days')->format('Y-m-d H:i:s'),
            ], [[
                'description' => $this->translator->translateTo($this->language($user), 'Account credit top-up'),
                'quantity' => 1,
                'unit_amount' => $amount,
                'tax_rate_bp' => 0,
                'total' => $amount,
            ]]);
        });
    }

    /**
     * Applies the effects of a full payment. Must be called inside the
     * payment transaction with the invoice row locked.
     *
     * @param array<string, mixed> $invoice locked invoice row
     */
    public function markPaid(array $invoice, int $transactionId): void
    {
        if ($invoice['status'] !== InvoiceRepository::STATUS_UNPAID) {
            throw new RuntimeException('Only unpaid invoices can be marked as paid.');
        }

        $id = (int) $invoice['id'];
        $now = $this->clock->nowString();
        $this->invoices->update($id, ['status' => InvoiceRepository::STATUS_PAID, 'paid_at' => $now]);

        switch ($invoice['type']) {
            case InvoiceRepository::TYPE_ORDER:
                if ($invoice['order_id'] !== null) {
                    $this->orders->update((int) $invoice['order_id'], ['status' => OrderRepository::STATUS_PAID, 'paid_at' => $now]);
                    $this->jobs->dispatch(self::JOB_FULFIL_ORDER, ['order_id' => (int) $invoice['order_id']], self::JOB_FULFIL_ORDER . ':' . $invoice['order_id']);
                }
                break;

            case InvoiceRepository::TYPE_RENEWAL:
                $this->applyRenewal($invoice);
                break;

            case InvoiceRepository::TYPE_UPGRADE:
                // The remote change runs in the queue; the payment is never blocked by an integration.
                $this->jobs->dispatch(self::JOB_APPLY_CHANGE, ['invoice_id' => $id], self::JOB_APPLY_CHANGE . ':invoice:' . $id);
                break;

            case InvoiceRepository::TYPE_ADDON:
                // Paid: the add-on is set up in the queue (by its provisioner or by staff).
                foreach ($this->db->fetchAll("SELECT `id` FROM `nx_service_addons` WHERE `invoice_id` = ? AND `status` = 'pending_payment' FOR UPDATE", [$id]) as $booked) {
                    $this->addons->update((int) $booked['id'], ['status' => \Nebrix\Service\Addon\AddonRepository::PENDING]);
                    $this->jobs->dispatch(self::JOB_PROVISION_ADDON, ['service_addon_id' => (int) $booked['id']], self::JOB_PROVISION_ADDON . ':' . $booked['id']);
                }
                break;

            case InvoiceRepository::TYPE_CREDIT:
                $this->credit->adjust((int) $invoice['user_id'], (int) $invoice['total'], 'Credit top-up ' . $invoice['number'], 'invoice', (string) $id);
                break;

            case InvoiceRepository::TYPE_GIFT_CARD:
                // The code is created and e-mailed only now, after the payment was confirmed –
                // unless the fraud check holds the purchase for review (issued on approval).
                if (!$this->fraud->holdGiftCard($invoice, $transactionId)) {
                    $this->giftCards->issueForInvoice($invoice);
                }
                break;
        }

        $user = $this->users->find((int) $invoice['user_id']);
        $transaction = $this->db->fetchOne('SELECT `gateway`, `amount`, `currency` FROM `nx_transactions` WHERE `id` = ?', [$transactionId]);
        if ($user !== null && $transaction !== null) {
            $this->mailer->queue($user->email, $user->displayName(), 'payment_confirmation', [
                'name' => $user->displayName(),
                'invoice_number' => (string) $invoice['number'],
                'amount' => Money::format((int) $transaction['amount'], (string) $transaction['currency']),
                'gateway' => ucfirst((string) $transaction['gateway']),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function applyRenewal(array $invoice): void
    {
        if ($invoice['service_id'] === null) {
            return;
        }

        $serviceId = (int) $invoice['service_id'];
        $service = $this->db->fetchOne('SELECT `status`, `next_due_at`, `billing_cycle`, `suspension_reason` FROM `nx_services` WHERE `id` = ? FOR UPDATE', [$serviceId]);
        if ($service === null || in_array($service['status'], [Service::STATUS_TERMINATED, Service::STATUS_CANCELLED], true)) {
            return;
        }

        // The new period starts at the invoiced period start, not at the payment date.
        $periodEnd = $this->db->fetchValue('SELECT MAX(`period_end`) FROM `nx_invoice_items` WHERE `invoice_id` = ?', [(int) $invoice['id']]);
        $nextDue = is_string($periodEnd)
            ? $periodEnd
            : BillingCycle::advance(new \DateTimeImmutable((string) $service['next_due_at'], new \DateTimeZone('UTC')), (string) $service['billing_cycle'])->format('Y-m-d H:i:s');

        $this->services->update($serviceId, ['next_due_at' => $nextDue]);

        if ($service['status'] === Service::STATUS_SUSPENDED && $service['suspension_reason'] === 'overdue') {
            $this->jobs->dispatch(self::JOB_UNSUSPEND_SERVICE, ['service_id' => $serviceId, 'invoice_id' => (int) $invoice['id']], self::JOB_UNSUSPEND_SERVICE . ':' . $serviceId . ':' . $invoice['id']);
        }
    }

    public function cancel(int $invoiceId): void
    {
        $this->db->transaction(function () use ($invoiceId): void {
            $invoice = $this->invoices->lock($invoiceId);
            if ($invoice === null || $invoice['status'] !== InvoiceRepository::STATUS_UNPAID) {
                throw new RuntimeException('Only unpaid invoices can be cancelled.');
            }
            $this->invoices->update($invoiceId, ['status' => InvoiceRepository::STATUS_CANCELLED, 'cancelled_at' => $this->clock->nowString()]);
            // An issued invoice is not deleted or changed: a cancellation document voids it.
            $this->createCorrection($invoice, (int) $invoice['total']);
            if ($invoice['order_id'] !== null && $invoice['type'] === InvoiceRepository::TYPE_ORDER) {
                $this->orders->update((int) $invoice['order_id'], ['status' => OrderRepository::STATUS_CANCELLED, 'cancelled_at' => $this->clock->nowString()]);
                $this->coupons->releaseForOrder((int) $invoice['order_id']);
                foreach ($this->orders->items((int) $invoice['order_id']) as $item) {
                    if ($item['product_id'] !== null) {
                        $this->db->run('UPDATE `nx_products` SET `stock` = `stock` + 1 WHERE `id` = ? AND `stock` IS NOT NULL', [(int) $item['product_id']]);
                    }
                }
            }
            if ($invoice['type'] === InvoiceRepository::TYPE_ADDON) {
                // The add-on was never paid: it is not set up.
                $this->db->run("UPDATE `nx_service_addons` SET `status` = 'cancelled', `updated_at` = ? WHERE `invoice_id` = ? AND `status` = 'pending_payment'", [$this->clock->nowString(), $invoiceId]);
            }
            if ($invoice['type'] === InvoiceRepository::TYPE_UPGRADE) {
                // The upgrade does not happen; the reserved unit of the target product is free again.
                $change = $this->db->fetchOne("SELECT `id`, `to_product_id`, `configuration` FROM `nx_service_changes` WHERE `invoice_id` = ? AND `status` = 'pending_payment' FOR UPDATE", [$invoiceId]);
                if ($change !== null) {
                    $this->db->update('nx_service_changes', ['status' => 'cancelled', 'error' => 'The invoice was cancelled.', 'updated_at' => $this->clock->nowString()], ['id' => $change['id']]);
                    // Configuration changes keep the product and reserved no stock.
                    if ($change['configuration'] === null) {
                        $this->db->run('UPDATE `nx_products` SET `stock` = `stock` + 1 WHERE `id` = ? AND `stock` IS NOT NULL', [(int) $change['to_product_id']]);
                    }
                }
            }
        });
    }

    /**
     * Cancellation or correction document for an invoice: the full amount
     * mirrors all items (cancellation invoice), a partial amount (refund)
     * becomes one line with the invoice's tax rate. The document refers to
     * the original invoice and keeps its recipient and tax treatment.
     *
     * @param array<string, mixed> $invoice
     * @return int|null ID of the document (null for documents that are themselves corrections or zero amounts)
     */
    public function createCorrection(array $invoice, int $gross): ?int
    {
        if ($invoice['type'] === InvoiceRepository::TYPE_CREDIT_NOTE || $gross <= 0) {
            return null;
        }
        $items = $this->invoices->items((int) $invoice['id']);
        if ($gross >= (int) $invoice['total']) {
            $lines = array_map(static fn (array $item): array => [
                'order_item_id' => $item['order_item_id'],
                'service_id' => $item['service_id'],
                'description' => (string) $item['description'],
                'quantity' => (int) $item['quantity'],
                'unit_amount' => (int) $item['unit_amount'],
                'tax_rate_bp' => (int) $item['tax_rate_bp'],
                'total' => (int) $item['total'],
                'period_start' => $item['period_start'],
                'period_end' => $item['period_end'],
            ], $items);
            [$net, $tax] = [(int) $invoice['subtotal'], (int) $invoice['tax']];
        } else {
            $rate = (int) ($items[0]['tax_rate_bp'] ?? 0);
            [$net, $tax] = self::splitGross($gross, $rate);
            $lines = [[
                'service_id' => $invoice['service_id'],
                'description' => $this->translator->translateTo($this->language($this->users->find((int) $invoice['user_id'])), 'Partial refund for invoice :number', ['number' => (string) $invoice['number']]),
                'quantity' => 1,
                'unit_amount' => $net,
                'tax_rate_bp' => $rate,
                'total' => $net,
            ]];
        }

        $id = $this->invoices->create([
            'number' => $this->nextNumber('credit_note'),
            'user_id' => (int) $invoice['user_id'],
            'order_id' => $invoice['order_id'],
            'service_id' => $invoice['service_id'],
            'reference_invoice_id' => (int) $invoice['id'],
            'type' => InvoiceRepository::TYPE_CREDIT_NOTE,
            'status' => InvoiceRepository::STATUS_ISSUED,
            'currency' => (string) $invoice['currency'],
            'subtotal' => $net,
            'tax' => $tax,
            'total' => $net + $tax,
            'tax_category' => $invoice['tax_category'] ?? null,
            'tax_note' => $invoice['tax_note'] ?? null,
            'tax_country' => $invoice['tax_country'] ?? null,
            'billing_details' => $invoice['billing_details'],
            'due_at' => $this->clock->nowString(),
        ], $lines);

        $user = $this->users->find((int) $invoice['user_id']);
        if ($user !== null) {
            $this->mailer->queue($user->email, $user->displayName(), 'invoice_correction', [
                'name' => $user->displayName(),
                'document_number' => (string) ($this->invoices->find($id)['number'] ?? ''),
                'invoice_number' => (string) $invoice['number'],
                'amount' => Money::format($net + $tax, (string) $invoice['currency']),
                'document_url' => $this->url('/invoices/' . $id),
            ], null, [], $id);
        }

        return $id;
    }

    /**
     * Net and tax of a gross amount such that net + round(net × rate) equals
     * the gross amount whenever possible.
     *
     * @return array{0: int, 1: int}
     */
    public static function splitGross(int $gross, int $rateBp): array
    {
        $estimate = (int) round($gross * 10000 / (10000 + $rateBp));
        foreach ([0, -1, 1, -2, 2] as $delta) {
            $net = $estimate + $delta;
            if ($net + Money::tax($net, $rateBp) === $gross) {
                return [$net, $gross - $net];
            }
        }

        return [$estimate, $gross - $estimate];
    }

    private function url(string $path): string
    {
        return rtrim($this->config->string('app.url'), '/') . $path;
    }
}
