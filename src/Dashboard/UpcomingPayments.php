<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Auth\User;
use Nebrix\Billing\Money;
use Nebrix\Billing\Tax\TaxService;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Payment\PaymentMethodRepository;
use Nebrix\Payment\Stripe\StripeGateway;
use Nebrix\Service\Addon\AddonRepository;
use Nebrix\Settings\SettingsRepository;

/**
 * Timeline of the customer's next payments: open invoices and renewals
 * due within the next days that are not invoiced yet (estimated like the
 * renewal invoice: price of the next term and booked add-ons, VAT by the
 * customer's current tax treatment). For each entry it tells whether the
 * automatic payment from credit or with the saved payment method will
 * settle it – with the same conditions as AutoPayment and
 * SavedMethodAutoPayment; the credit balance is used up in date order.
 */
class UpcomingPayments
{
    public const DEFAULT_DAYS = 45;
    /** Smallest amount Stripe charges automatically (SavedMethodAutoPayment). */
    private const SAVED_MINIMUM = 50;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
        private readonly TaxService $taxes,
        private readonly AddonRepository $addons,
        private readonly StripeGateway $stripe,
        private readonly PaymentMethodRepository $methods,
    ) {
    }

    /**
     * @return list<array{date: string, title: string, reference: string, kind: string, amount: int, currency: string, estimated: bool, payer: string, method: string|null, overdue: bool, url: string}>
     */
    public function forUser(User $user, int $limit = 8): array
    {
        $now = $this->clock->now();
        $days = $this->settings->int('dashboard.upcoming_days') ?: self::DEFAULT_DAYS;
        $until = $now->modify('+' . max(7, min(120, $days)) . ' days')->format('Y-m-d H:i:s');
        $labels = [];
        $entries = [];

        // Open invoices (all of them: overdue ones first in the timeline).
        $invoices = $this->db->fetchAll(
            "SELECT i.`id`, i.`number`, i.`type`, i.`total`, i.`currency`, i.`due_at`, i.`service_id`, s.`name` AS service_name, s.`status` AS service_status, s.`cancel_at`
               FROM `nx_invoices` i LEFT JOIN `nx_services` s ON s.`id` = i.`service_id`
              WHERE i.`user_id` = ? AND i.`status` = 'unpaid' AND i.`total` > 0 ORDER BY i.`due_at`, i.`id` LIMIT 50",
            [$user->id],
        );
        $invoiced = [];
        foreach ($invoices as $invoice) {
            if ($invoice['service_id'] !== null) {
                $invoiced[(int) $invoice['service_id']] = true;
            }
            $renewal = $invoice['type'] === 'renewal'
                && ($invoice['service_id'] === null || (in_array($invoice['service_status'], ['active', 'suspended'], true) && $invoice['cancel_at'] === null));
            $entries[] = [
                'date' => (string) $invoice['due_at'],
                'title' => (string) ($invoice['service_name'] ?? $invoice['number']),
                'service_id' => $invoice['service_id'] !== null ? (int) $invoice['service_id'] : null,
                'reference' => (string) $invoice['number'],
                'kind' => 'invoice',
                'amount' => (int) $invoice['total'],
                'currency' => (string) $invoice['currency'],
                'estimated' => false,
                'autopay' => $renewal,
                'overdue' => (string) $invoice['due_at'] < $now->format('Y-m-d H:i:s'),
                'url' => '/invoices/' . (int) $invoice['id'],
            ];
        }

        // Renewals within the horizon that have no invoice yet.
        $services = $this->db->fetchAll(
            "SELECT s.`id`, s.`name`, s.`billing_cycle`, s.`recurring_amount`, s.`next_recurring_amount`, s.`tax_rate_bp`, s.`currency`, s.`next_due_at`, p.`tax_rate_bp` AS product_tax_rate_bp
               FROM `nx_services` s LEFT JOIN `nx_products` p ON p.`id` = s.`product_id`
              WHERE s.`user_id` = ? AND s.`status` IN ('active', 'suspended') AND s.`cancel_at` IS NULL AND s.`next_due_at` IS NOT NULL AND s.`next_due_at` <= ?
              ORDER BY s.`next_due_at`",
            [$user->id, $until],
        );
        $decision = $this->taxes->decide($user);
        $periodStarts = [];
        foreach ($services as $service) {
            $periodStarts[(int) $service['id']] = (string) $service['next_due_at'];
        }
        $addonsByService = $this->addons->renewableForServices($periodStarts);
        foreach ($services as $service) {
            if (isset($invoiced[(int) $service['id']]) || !BillingCycle::isRecurring((string) $service['billing_cycle'])) {
                continue;
            }
            $net = (int) ($service['next_recurring_amount'] ?? $service['recurring_amount']);
            $rate = $service['product_tax_rate_bp'] !== null ? $decision->rate((int) $service['product_tax_rate_bp']) : (int) $service['tax_rate_bp'];
            $gross = $net + Money::tax($net, $rate);
            foreach ($addonsByService[(int) $service['id']] ?? [] as $addon) {
                $addonNet = max(0, (int) $addon['recurring_amount']);
                $gross += $addonNet + Money::tax($addonNet, $decision->rate((int) $addon['tax_rate_bp']));
            }
            if ($gross <= 0) {
                continue;
            }
            $entries[] = [
                'date' => (string) $service['next_due_at'],
                'title' => (string) $service['name'],
                'service_id' => (int) $service['id'],
                'reference' => '',
                'kind' => 'renewal',
                'amount' => $gross,
                'currency' => (string) $service['currency'],
                'estimated' => true,
                'autopay' => true,
                'overdue' => false,
                'url' => '/services/' . (int) $service['id'],
            ];
        }
        usort($entries, static fn (array $a, array $b): int => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);
        $entries = array_slice($entries, 0, $limit);

        // Customer nicknames instead of product names.
        $serviceIds = array_values(array_filter(array_column($entries, 'service_id')));
        if ($serviceIds !== []) {
            foreach ($this->db->fetchAll('SELECT `service_id`, `nickname` FROM `nx_service_labels` WHERE `nickname` IS NOT NULL AND `service_id` IN (' . implode(',', array_fill(0, count($serviceIds), '?')) . ')', $serviceIds) as $row) {
                $labels[(int) $row['service_id']] = (string) $row['nickname'];
            }
        }

        return $this->payers($user, $entries, $labels);
    }

    /**
     * Who pays each entry: the credit balance (used up in date order), the
     * saved payment method or the customer.
     *
     * @param list<array<string, mixed>> $entries
     * @param array<int, string> $labels
     * @return list<array{date: string, title: string, reference: string, kind: string, amount: int, currency: string, estimated: bool, payer: string, method: string|null, overdue: bool, url: string}>
     */
    private function payers(User $user, array $entries, array $labels): array
    {
        $currency = $this->settings->string('general.default_currency') ?: 'EUR';
        $creditOn = $this->settings->bool('billing.auto_pay_credit') && $this->settings->bool('payments.credit.enabled') && (int) ($user->attribute('auto_pay_credit') ?? 1) === 1;
        $balance = $user->creditBalance;
        $method = null;
        if ($this->stripe->savedMethodsEnabled() && (int) ($user->attribute('auto_pay_saved') ?? 0) === 1) {
            $method = $this->methods->defaultFor($user->id);
        }

        $result = [];
        foreach ($entries as $entry) {
            $payer = 'manual';
            $label = null;
            if ($entry['autopay'] && $creditOn && strtoupper($entry['currency']) === $currency && $balance >= $entry['amount']) {
                $payer = 'credit';
                $balance -= $entry['amount'];
            } elseif ($entry['autopay'] && $method !== null && $entry['amount'] >= self::SAVED_MINIMUM
                && ($method['type'] !== 'sepa_debit' || strtoupper($entry['currency']) === 'EUR')) {
                $payer = 'saved';
                $label = $method['type'] === 'sepa_debit'
                    ? 'SEPA ' . ($method['last4'] !== null ? '•••• ' . $method['last4'] : '')
                    : ucfirst((string) ($method['brand'] ?? 'Card')) . ($method['last4'] !== null ? ' •••• ' . $method['last4'] : '');
            }
            $result[] = [
                'date' => $entry['date'],
                'title' => $entry['service_id'] !== null ? ($labels[$entry['service_id']] ?? $entry['title']) : $entry['title'],
                'reference' => $entry['reference'],
                'kind' => $entry['kind'],
                'amount' => $entry['amount'],
                'currency' => $entry['currency'],
                'estimated' => $entry['estimated'],
                'payer' => $payer,
                'method' => $label !== null ? trim($label) : null,
                'overdue' => $entry['overdue'],
                'url' => $entry['url'],
            ];
        }

        return $result;
    }
}
