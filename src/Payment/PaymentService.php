<?php

declare(strict_types=1);

namespace Nebrix\Payment;

use Nebrix\Billing\CreditService;
use Nebrix\Billing\InvoiceRepository;
use Nebrix\Billing\InvoiceService;
use Nebrix\Billing\OrderRepository;
use Nebrix\Core\Clock;
use Nebrix\Core\LoggerFactory;
use Nebrix\Database\Connection;
use Nebrix\Provisioning\ServiceManager;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use PDOException;
use Psr\Log\LoggerInterface;

/**
 * Gateway-independent payment bookkeeping (AUDIT C-07/C-08).
 *
 * - Only server-verified data reaches this class (webhook with valid
 *   signature, or a server-side capture/retrieve call) – never redirect
 *   parameters alone.
 * - Idempotent: a provider reference is recorded at most once per gateway
 *   and type (unique index); duplicates return the existing transaction.
 * - The amount and currency must match the invoice exactly; otherwise the
 *   payment is recorded as failed and staff are alerted.
 * - Every step is appended to nx_payment_events (immutable history).
 */
class PaymentService
{
    public function __construct(
        private readonly Connection $db,
        private readonly InvoiceRepository $invoices,
        private readonly InvoiceService $invoiceService,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly CreditService $credit,
        private readonly OrderRepository $orders,
        private readonly ServiceRepository $services,
        private readonly ServiceManager $serviceManager,
        private readonly \Nebrix\Settings\SettingsRepository $settings,
        private readonly \Nebrix\Finance\GiftCards\GiftCardService $giftCards,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function recordPayment(string $gateway, string $reference, int $invoiceId, int $amount, string $currency, array $metadata = []): PaymentOutcome
    {
        $currency = strtoupper($currency);

        return $this->db->transaction(function () use ($gateway, $reference, $invoiceId, $amount, $currency, $metadata): PaymentOutcome {
            $invoice = $this->invoices->lock($invoiceId);
            if ($invoice === null) {
                $this->event($gateway, 'payment.unknown_invoice', $reference, null, null, $amount, $currency, $metadata);

                return PaymentOutcome::rejected('Unknown invoice.');
            }

            $existing = $this->db->fetchOne(
                "SELECT * FROM `nx_transactions` WHERE `gateway` = ? AND `type` = 'payment' AND `reference` = ?",
                [$gateway, $reference],
            );
            if ($existing !== null && $existing['status'] === 'completed') {
                $this->event($gateway, 'payment.duplicate_ignored', $reference, $invoiceId, (int) $invoice['user_id'], $amount, $currency, []);
                // The webhook may have arrived first without the payer's country; the return flow adds it.
                if (($invoice['payment_country'] ?? null) === null && $invoice['status'] === InvoiceRepository::STATUS_PAID) {
                    $this->recordLocationEvidence($invoice, $metadata['payer_country'] ?? null, $gateway, $reference);
                }

                return PaymentOutcome::duplicate((int) $existing['id']);
            }

            // Defensive: a negative invoice or payment is never booked, and only the free and manual paths
            // settle an invoice of 0 (a gateway or credit "payment" of nothing must not complete an order).
            if ($amount < 0 || (int) $invoice['total'] < 0 || ($amount === 0 && !in_array($gateway, ['free', 'manual'], true))) {
                $this->event($gateway, 'payment.invalid_amount', $reference, $invoiceId, (int) $invoice['user_id'], $amount, $currency, $metadata + ['expected_amount' => (int) $invoice['total']]);
                $this->logger->warning('Payment with an invalid amount refused', ['gateway' => $gateway, 'invoice' => $invoiceId, 'reference' => $reference, 'amount' => $amount]);

                return PaymentOutcome::rejected('The paid amount does not match the invoice. Our team has been notified.');
            }

            if ($currency !== strtoupper((string) $invoice['currency']) || $amount !== (int) $invoice['total']) {
                $transactionId = $this->upsertTransaction($existing, $gateway, $reference, $invoice, $amount, $currency, 'failed', 'Amount or currency does not match the invoice.', $metadata);
                $this->event($gateway, 'payment.amount_mismatch', $reference, $invoiceId, (int) $invoice['user_id'], $amount, $currency, $metadata + ['expected_amount' => (int) $invoice['total'], 'expected_currency' => $invoice['currency']]);
                $this->logger->warning('Payment amount/currency mismatch', ['gateway' => $gateway, 'invoice' => $invoiceId, 'reference' => $reference]);

                return PaymentOutcome::rejected('The paid amount does not match the invoice. Our team has been notified.', $transactionId);
            }

            $transactionId = $this->upsertTransaction($existing, $gateway, $reference, $invoice, $amount, $currency, 'completed', null, $metadata);

            if ($invoice['status'] !== InvoiceRepository::STATUS_UNPAID) {
                // Paid twice (e.g. two providers in parallel) – keep the money traceable for a refund.
                $this->event($gateway, 'payment.overpayment', $reference, $invoiceId, (int) $invoice['user_id'], $amount, $currency, ['invoice_status' => $invoice['status']]);
                $this->logger->warning('Invoice paid more than once', ['invoice' => $invoiceId, 'gateway' => $gateway]);

                return PaymentOutcome::completed($transactionId, false);
            }

            $this->invoiceService->markPaid($invoice, $transactionId);
            $this->event($gateway, 'payment.completed', $reference, $invoiceId, (int) $invoice['user_id'], $amount, $currency, $metadata);
            $this->recordLocationEvidence($invoice, $metadata['payer_country'] ?? null, $gateway, $reference);

            return PaymentOutcome::completed($transactionId, true);
        });
    }

    /**
     * OSS location evidence: the country the payment provider reports (card
     * issuer, bank account, PayPal account) is stored with the invoice. When it
     * contradicts the billing country the tax was based on, the invoice is
     * flagged for review – two non-contradictory pieces of evidence are needed
     * for the place of supply of electronic services to consumers.
     */
    /**
     * @param array<string, mixed> $invoice
     */
    private function recordLocationEvidence(array $invoice, mixed $country, string $gateway, string $reference): void
    {
        $country = is_string($country) ? strtoupper(trim($country)) : '';
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return;
        }
        // The country the tax was based on; top-ups and customers without a tax country
        // fall back to the billing address snapshot.
        $billing = strtoupper((string) ($invoice['tax_country'] ?? ''));
        if ($billing === '') {
            $snapshot = json_decode((string) ($invoice['billing_details'] ?? ''), true);
            $billing = is_array($snapshot) ? strtoupper(trim((string) ($snapshot['country'] ?? ''))) : '';
        }
        $category = (string) ($invoice['tax_category'] ?? '');
        $home = strtoupper($this->settings->string('tax.home_country') ?: 'DE');
        // Reverse charge (VAT ID) and small-business invoices do not depend on the consumer's location,
        // nor does the sale of a gift card (not a taxable supply; VAT follows when the credit is used).
        $consumer = !in_array($category, ['AE', 'E'], true) && $invoice['type'] !== InvoiceRepository::TYPE_GIFT_CARD;
        $conflict = $consumer && ($billing !== '' ? $billing !== $country : $country !== $home);
        try {
            $this->db->update('nx_invoices', ['payment_country' => $country, 'location_conflict' => $conflict ? 1 : 0], ['id' => (int) $invoice['id']]);
            if ($conflict) {
                $this->event($gateway, 'tax.location_conflict', $reference, (int) $invoice['id'], (int) $invoice['user_id'], null, null, ['billing_country' => $billing !== '' ? $billing : null, 'payment_country' => $country]);
                $this->logger->warning('Location evidence conflict', ['invoice' => $invoice['id'], 'billing_country' => $billing, 'payment_country' => $country]);
            }
        } catch (PDOException $exception) {
            // Evidence is auxiliary: it must not undo a confirmed payment. A deadlock already
            // rolled the transaction back and is passed on (the provider retries).
            if (in_array((int) ($exception->errorInfo[1] ?? 0), [1213], true)) {
                throw $exception;
            }
            $this->logger->error('Location evidence could not be stored', ['invoice' => $invoice['id'], 'message' => $exception->getMessage()]);
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function recordFailure(string $gateway, string $reference, ?int $invoiceId, string $reason, array $metadata = []): void
    {
        $invoice = $invoiceId !== null ? $this->invoices->find($invoiceId) : null;
        $this->event($gateway, 'payment.failed', $reference, $invoiceId, $invoice !== null ? (int) $invoice['user_id'] : null, null, null, $metadata + ['reason' => $reason]);

        if ($invoice === null) {
            return;
        }

        try {
            $this->db->insert('nx_transactions', [
                'invoice_id' => $invoiceId,
                'user_id' => (int) $invoice['user_id'],
                'gateway' => $gateway,
                'type' => 'payment',
                'status' => 'failed',
                'amount' => (int) $invoice['total'],
                'currency' => (string) $invoice['currency'],
                'reference' => $reference,
                'failure_reason' => mb_substr($reason, 0, 255),
                'metadata' => $metadata === [] ? null : json_encode(LoggerFactory::redact($metadata), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'created_at' => $this->clock->nowString(),
                'updated_at' => $this->clock->nowString(),
            ]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062) {
                throw $exception;
            }
            // Already recorded for this reference.
        }
    }

    /**
     * Records a dispute / chargeback opened by the payer's bank or PayPal.
     * The money may be lost, so the effects of the payment are reversed as
     * for a full refund (services suspended, top-up credit removed); staff
     * reactivate them if the dispute is won. Idempotent per dispute ID.
     *
     * @param array<string, mixed> $metadata
     */
    public function recordDispute(string $gateway, string $disputeId, string $paymentReference, ?int $amount, ?string $currency, array $metadata = []): PaymentOutcome
    {
        return $this->db->transaction(function () use ($gateway, $disputeId, $paymentReference, $amount, $currency, $metadata): PaymentOutcome {
            $payment = $this->db->fetchOne(
                "SELECT * FROM `nx_transactions` WHERE `gateway` = ? AND `type` = 'payment' AND `reference` = ? AND `status` = 'completed' FOR UPDATE",
                [$gateway, $paymentReference],
            );
            if ($payment === null) {
                $this->event($gateway, 'dispute.unknown_payment', $disputeId, null, null, $amount, $currency, $metadata + ['payment_reference' => $paymentReference]);

                return PaymentOutcome::rejected('The disputed payment is unknown.');
            }

            $known = $this->db->fetchValue("SELECT `id` FROM `nx_payment_events` WHERE `gateway` = ? AND `event_type` = 'payment.disputed' AND `reference` = ?", [$gateway, $disputeId]);
            if ($known !== null) {
                return PaymentOutcome::duplicate((int) $payment['id']);
            }

            $invoiceId = $payment['invoice_id'] !== null ? (int) $payment['invoice_id'] : null;
            $this->event($gateway, 'payment.disputed', $disputeId, $invoiceId, (int) $payment['user_id'], $amount ?? (int) $payment['amount'], $currency ?? (string) $payment['currency'], $metadata + ['payment_reference' => $paymentReference]);

            $refunded = (int) $this->db->fetchValue("SELECT COALESCE(SUM(`amount`), 0) FROM `nx_transactions` WHERE `parent_id` = ? AND `type` = 'refund' AND `status` = 'completed'", [(int) $payment['id']]);
            $atRisk = min($amount ?? (int) $payment['amount'], (int) $payment['amount'] - $refunded);
            $invoice = $invoiceId !== null ? $this->invoices->lock($invoiceId) : null;
            if ($invoice !== null && $atRisk > 0) {
                $this->reverseInvoiceEffects($gateway, $disputeId, $invoice, $atRisk, true, 'Payment disputed');
            }
            $this->logger->warning('Payment disputed', ['gateway' => $gateway, 'dispute' => $disputeId, 'invoice' => $invoiceId]);

            return PaymentOutcome::completed((int) $payment['id'], true);
        });
    }

    /**
     * Undoes what a payment bought when the money goes back to the payer.
     * Runs inside the refund/dispute transaction with the invoice locked.
     *
     * - Credit top-up: the refunded amount is removed from the balance (it
     *   may become negative if the credit was already spent; the account's
     *   services are suspended then).
     * - Gift card: the card is voided or, if redeemed, its credit taken back
     *   from the redeeming account (suspended like a top-up when that leaves
     *   it in debt) – unless the money returned stays within the surplus of
     *   an invoice paid more than once.
     * - Order / renewal, fully refunded or disputed: active services are
     *   suspended, not-yet-provisioned ones cancelled, the unfulfilled order
     *   cancelled. Nothing is deleted; staff decide about termination.
     *
     * @param array<string, mixed> $invoice
     */
    private function reverseInvoiceEffects(string $gateway, string $reference, array $invoice, int $amount, bool $complete, string $reason): void
    {
        $invoiceId = (int) $invoice['id'];
        $userId = (int) $invoice['user_id'];
        $label = sprintf('%s (invoice %s)', $reason, (string) $invoice['number']);

        if ($invoice['type'] === InvoiceRepository::TYPE_GIFT_CARD) {
            // Paid more than once (e.g. with two providers): as long as the money returned stays
            // within the surplus, the card is still paid for by the remaining payment.
            $standing = $this->standingAmount($invoiceId);
            if ($standing >= (int) $invoice['total']) {
                $this->event($gateway, 'gift_card.kept', $reference, $invoiceId, $userId, $amount, (string) $invoice['currency'], ['standing' => $standing, 'reason' => 'within_overpayment']);

                return;
            }
            // The bought gift card is voided (or its credit taken back if it was redeemed).
            $affected = $this->giftCards->reverseForInvoice($invoice, $reason);
            $this->event($gateway, 'gift_card.reversed', $reference, $invoiceId, $userId, $amount, (string) $invoice['currency'], $affected !== null ? ['redeemed_by' => $affected['user_id'], 'balance_after' => $affected['balance']] : []);
            if ($affected !== null && $affected['balance'] < 0) {
                // The redeemed credit was already spent: the redeeming account is in debt, exactly as after a reversed top-up.
                $this->suspendAccountInDebt($gateway, $reference, $invoiceId, $affected['user_id'], $label);
            }

            return;
        }

        if ($invoice['type'] === InvoiceRepository::TYPE_CREDIT) {
            if (in_array($invoice['status'], [InvoiceRepository::STATUS_PAID, InvoiceRepository::STATUS_REFUNDED], true) && $amount > 0) {
                $balance = $this->credit->adjust($userId, -$amount, $label, 'invoice', (string) $invoiceId, null, true);
                $this->event($gateway, 'credit.reversed', $reference, $invoiceId, $userId, $amount, (string) $invoice['currency'], ['balance_after' => $balance]);
                if ($balance < 0) {
                    $this->suspendAccountInDebt($gateway, $reference, $invoiceId, $userId, $label);
                }
            }

            return;
        }

        if (!$complete) {
            return; // partial refunds (goodwill) keep the services running
        }

        $serviceIds = [];
        // Renewal or upgrade: the service the money was for.
        if (in_array($invoice['type'], [InvoiceRepository::TYPE_RENEWAL, InvoiceRepository::TYPE_UPGRADE], true) && $invoice['service_id'] !== null) {
            $serviceIds[] = (int) $invoice['service_id'];
        } elseif ($invoice['type'] === InvoiceRepository::TYPE_ORDER && $invoice['order_id'] !== null) {
            $orderId = (int) $invoice['order_id'];
            $this->orders->update($orderId, ['status' => OrderRepository::STATUS_CANCELLED, 'cancelled_at' => $this->clock->nowString()]);
            foreach ($this->db->fetchAll('SELECT s.`id` FROM `nx_services` s JOIN `nx_order_items` oi ON oi.`id` = s.`order_item_id` WHERE oi.`order_id` = ?', [$orderId]) as $row) {
                $serviceIds[] = (int) $row['id'];
            }
        }

        $affected = ['suspended' => [], 'cancelled' => [], 'review' => []];
        foreach ($serviceIds as $serviceId) {
            $service = $this->services->find($serviceId);
            if ($service === null) {
                continue;
            }
            if ($service->status === Service::STATUS_ACTIVE) {
                $this->serviceManager->suspend($service, $label, null);
                $affected['suspended'][] = $serviceId;
            } elseif ($service->status === Service::STATUS_PENDING) {
                $this->services->update($serviceId, ['status' => Service::STATUS_CANCELLED, 'cancelled_at' => $this->clock->nowString()]);
                $affected['cancelled'][] = $serviceId;
            } elseif (in_array($service->status, [Service::STATUS_PROVISIONING, Service::STATUS_FAILED], true)) {
                $affected['review'][] = $serviceId;
            }
        }

        if ($affected !== ['suspended' => [], 'cancelled' => [], 'review' => []]) {
            $this->event($gateway, 'services.reversed', $reference, $invoiceId, $userId, null, null, $affected);
        }
    }

    /**
     * Credit that was already spent has been taken back (reversed top-up or
     * redeemed gift card): the account is in debt. Its active services are
     * suspended until the balance is settled and staff reactivate them.
     */
    private function suspendAccountInDebt(string $gateway, string $reference, int $invoiceId, int $userId, string $label): void
    {
        $suspended = [];
        foreach ($this->db->fetchAll("SELECT `id` FROM `nx_services` WHERE `user_id` = ? AND `status` = 'active'", [$userId]) as $row) {
            $service = $this->services->find((int) $row['id']);
            if ($service !== null) {
                $this->serviceManager->suspend($service, $label . ' – negative credit balance', null);
                $suspended[] = $service->id;
            }
        }
        if ($suspended !== []) {
            $this->event($gateway, 'services.reversed', $reference, $invoiceId, $userId, null, null, ['suspended' => $suspended, 'cancelled' => [], 'review' => [], 'reason' => 'negative_credit']);
        }
    }

    /**
     * Money that still stands for an invoice: its completed payments minus
     * their refunds; a payment under a dispute (chargeback) counts as lost up
     * to the disputed amount. Above the invoice total when it was paid twice.
     */
    public function standingAmount(int $invoiceId): int
    {
        $disputed = [];
        foreach ($this->db->fetchAll("SELECT `gateway`, `amount`, `payload` FROM `nx_payment_events` WHERE `invoice_id` = ? AND `event_type` = 'payment.disputed'", [$invoiceId]) as $event) {
            $payload = json_decode((string) ($event['payload'] ?? ''), true);
            if (is_array($payload) && is_string($payload['payment_reference'] ?? null)) {
                $key = $event['gateway'] . "\0" . $payload['payment_reference'];
                $disputed[$key] = ($disputed[$key] ?? 0) + (int) $event['amount'];
            }
        }
        $standing = 0;
        $payments = $this->db->fetchAll(
            "SELECT t.`gateway`, t.`reference`, t.`amount`,
                    (SELECT COALESCE(SUM(r.`amount`), 0) FROM `nx_transactions` r WHERE r.`parent_id` = t.`id` AND r.`type` = 'refund' AND r.`status` = 'completed') AS refunded
               FROM `nx_transactions` t WHERE t.`invoice_id` = ? AND t.`type` = 'payment' AND t.`status` = 'completed'",
            [$invoiceId],
        );
        foreach ($payments as $payment) {
            $lost = (int) $payment['refunded'] + ($disputed[$payment['gateway'] . "\0" . $payment['reference']] ?? 0);
            $standing += max(0, (int) $payment['amount'] - $lost);
        }

        return $standing;
    }

    /**
     * Records a completed refund (idempotent per refund reference).
     *
     * @param array<string, mixed> $metadata
     */
    public function recordRefund(string $gateway, string $refundReference, string $paymentReference, int $amount, string $currency, array $metadata = []): PaymentOutcome
    {
        return $this->db->transaction(function () use ($gateway, $refundReference, $paymentReference, $amount, $currency, $metadata): PaymentOutcome {
            $payment = $this->db->fetchOne(
                "SELECT * FROM `nx_transactions` WHERE `gateway` = ? AND `type` = 'payment' AND `reference` = ? AND `status` = 'completed' FOR UPDATE",
                [$gateway, $paymentReference],
            );
            if ($payment === null) {
                $this->event($gateway, 'refund.unknown_payment', $refundReference, null, null, $amount, $currency, $metadata + ['payment_reference' => $paymentReference]);

                return PaymentOutcome::rejected('The refunded payment is unknown.');
            }

            $existing = $this->db->fetchValue("SELECT `id` FROM `nx_transactions` WHERE `gateway` = ? AND `type` = 'refund' AND `reference` = ?", [$gateway, $refundReference]);
            if ($existing !== null) {
                return PaymentOutcome::duplicate((int) $existing);
            }

            $alreadyRefunded = (int) $this->db->fetchValue("SELECT COALESCE(SUM(`amount`), 0) FROM `nx_transactions` WHERE `parent_id` = ? AND `type` = 'refund' AND `status` = 'completed'", [(int) $payment['id']]);
            if (strtoupper($currency) !== $payment['currency'] || $amount <= 0 || $alreadyRefunded + $amount > (int) $payment['amount']) {
                $this->event($gateway, 'refund.invalid_amount', $refundReference, $payment['invoice_id'] !== null ? (int) $payment['invoice_id'] : null, (int) $payment['user_id'], $amount, $currency, $metadata);

                return PaymentOutcome::rejected('The refund exceeds the payment.');
            }

            $now = $this->clock->nowString();
            $id = $this->db->insert('nx_transactions', [
                'invoice_id' => $payment['invoice_id'],
                'user_id' => (int) $payment['user_id'],
                'parent_id' => (int) $payment['id'],
                'gateway' => $gateway,
                'type' => 'refund',
                'status' => 'completed',
                'amount' => $amount,
                'currency' => strtoupper($currency),
                'reference' => $refundReference,
                'metadata' => $metadata === [] ? null : json_encode(LoggerFactory::redact($metadata), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($payment['invoice_id'] !== null) {
                $invoice = $this->invoices->lock((int) $payment['invoice_id']);
                if ($invoice !== null) {
                    $refunded = (int) $invoice['amount_refunded'] + $amount;
                    $fullyRefunded = $refunded >= (int) $invoice['total'];
                    $this->invoices->update((int) $invoice['id'], [
                        'amount_refunded' => $refunded,
                        'status' => $fullyRefunded ? InvoiceRepository::STATUS_REFUNDED : $invoice['status'],
                    ]);
                    // Correction document for the refunded amount (refers to the invoice).
                    $this->invoiceService->createCorrection($invoice, $amount);
                    $this->reverseInvoiceEffects($gateway, $refundReference, $invoice, $amount, $fullyRefunded, 'Payment refunded');
                }
            }

            $this->event($gateway, 'refund.completed', $refundReference, $payment['invoice_id'] !== null ? (int) $payment['invoice_id'] : null, (int) $payment['user_id'], $amount, $currency, $metadata + ['payment_reference' => $paymentReference]);

            return PaymentOutcome::completed($id, true);
        });
    }

    /**
     * Appends to the immutable payment history.
     *
     * @param array<string, mixed> $payload
     */
    public function event(string $gateway, string $type, ?string $reference, ?int $invoiceId, ?int $userId, ?int $amount, ?string $currency, array $payload = []): void
    {
        $this->db->insert('nx_payment_events', [
            'gateway' => $gateway,
            'event_type' => $type,
            'reference' => $reference !== null ? mb_substr($reference, 0, 191) : null,
            'invoice_id' => $invoiceId,
            'user_id' => $userId,
            'amount' => $amount,
            'currency' => $currency !== null ? strtoupper($currency) : null,
            'payload' => $payload === [] ? null : json_encode(LoggerFactory::redact($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'created_at' => $this->clock->nowString(),
        ]);
    }

    /**
     * @param array<string, mixed>|null $existing
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $metadata
     */
    private function upsertTransaction(?array $existing, string $gateway, string $reference, array $invoice, int $amount, string $currency, string $status, ?string $failure, array $metadata): int
    {
        $now = $this->clock->nowString();
        $data = [
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'failure_reason' => $failure,
            'metadata' => $metadata === [] ? null : json_encode(LoggerFactory::redact($metadata), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'updated_at' => $now,
        ];

        if ($existing !== null) {
            $this->db->update('nx_transactions', $data, ['id' => (int) $existing['id']]);

            return (int) $existing['id'];
        }

        return $this->db->insert('nx_transactions', $data + [
            'invoice_id' => (int) $invoice['id'],
            'user_id' => (int) $invoice['user_id'],
            'gateway' => $gateway,
            'type' => 'payment',
            'reference' => $reference,
            'created_at' => $now,
        ]);
    }
}
