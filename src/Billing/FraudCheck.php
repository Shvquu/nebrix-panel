<?php

declare(strict_types=1);

namespace Nebrix\Billing;

use DateTimeImmutable;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Finance\GiftCards\GiftCardService;
use Nebrix\Mail\Mailer;
use Nebrix\Queue\JobQueue;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;

/**
 * Fraud check of paid orders before they are set up and of paid gift card
 * purchases before their code is issued (setting fraud.enabled).
 *
 * Rules use only data the panel already has – no external lookups: throw-away
 * e-mail domains, payment country (card issuer / PayPal account) differing
 * from the billing country, many orders in a short time, several accounts
 * ordering from the same IP address, new accounts with high order values,
 * earlier chargebacks and earlier rejections, and – for orders paid with
 * account credit – credit that was funded shortly before by a top-up from a
 * foreign payment country or by a redeemed gift card (the "carding chain":
 * a stolen card buys a gift card or credit, the credit then pays an order
 * without any payer country). Each matching rule adds points; from the
 * review score on, the order or gift card waits in Admin → Order review until
 * staff approve it (the order is set up / the code is issued and e-mailed)
 * or reject it (nothing is set up or issued; a refund is issued by staff
 * through the payment).
 *
 * Not assessed: renewals, upgrades and add-on invoices – they extend
 * services that already passed the check with their order – and credit
 * top-ups themselves (their credit is assessed when it pays an order).
 */
class FraudCheck
{
    public const STATUS_CLEAR = 'clear';
    public const STATUS_REVIEW = 'review';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /** Window in which credit funding counts as "recent" for orders paid with credit. */
    private const CREDIT_WINDOW_DAYS = 7;

    /** @var list<string>|null */
    private ?array $disposable = null;

    public function __construct(
        private readonly Connection $db,
        private readonly SettingsRepository $settings,
        private readonly UserRepository $users,
        private readonly JobQueue $jobs,
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly Clock $clock,
        private readonly GiftCardService $giftCards,
        private readonly string $listFile = __DIR__ . '/../../resources/fraud/disposable-domains.txt',
    ) {
    }

    /**
     * Called by the fulfilment job: whether the order may be set up now.
     * The first call assesses the order; held orders return false until staff
     * approve them.
     */
    public function clearForFulfilment(int $orderId): bool
    {
        if (!$this->settings->bool('fraud.enabled')) {
            return true;
        }
        $order = $this->db->fetchOne('SELECT * FROM `nx_orders` WHERE `id` = ?', [$orderId]);
        if ($order === null) {
            return true; // the fulfilment reports the missing order
        }
        $status = $order['fraud_status'];
        if ($status === null) {
            $result = $this->assess($order);
            $status = $result['score'] >= $this->reviewScore() ? self::STATUS_REVIEW : self::STATUS_CLEAR;
            $updated = $this->db->run(
                'UPDATE `nx_orders` SET `fraud_score` = ?, `fraud_status` = ?, `fraud_reasons` = ?, `fraud_checked_at` = ? WHERE `id` = ? AND `fraud_status` IS NULL',
                [min(65535, $result['score']), $status, json_encode($result['reasons'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $this->clock->nowString(), $orderId],
            )->rowCount();
            if ($updated === 0) {
                $status = (string) $this->db->fetchValue('SELECT `fraud_status` FROM `nx_orders` WHERE `id` = ?', [$orderId]);
            } elseif ($status === self::STATUS_REVIEW) {
                $this->logger->warning('Order held for fraud review', ['order' => $orderId, 'score' => $result['score'], 'rules' => array_column($result['reasons'], 'rule')]);
                $this->notifyCustomer((int) $order['user_id'], 'order_review', ['order_number' => (string) $order['number']]);
            }
        }

        return in_array($status, [self::STATUS_CLEAR, self::STATUS_APPROVED], true);
    }

    /**
     * Called when a gift card purchase is paid (inside the payment
     * transaction, before the code is issued): whether the code must be held
     * for review. Idempotent per invoice.
     *
     * @param array<string, mixed> $invoice the locked purchase invoice
     */
    public function holdGiftCard(array $invoice, int $transactionId): bool
    {
        if (!$this->settings->bool('fraud.enabled') || ($invoice['type'] ?? null) !== InvoiceRepository::TYPE_GIFT_CARD) {
            return false;
        }
        $invoiceId = (int) $invoice['id'];
        $status = $this->db->fetchValue('SELECT `fraud_status` FROM `nx_invoices` WHERE `id` = ?', [$invoiceId]);
        if (is_string($status)) {
            return in_array($status, [self::STATUS_REVIEW, self::STATUS_REJECTED], true);
        }

        // The payer's country is stored with the invoice only after this step; the transaction has it.
        $payerCountry = is_string($invoice['payment_country'] ?? null) && $invoice['payment_country'] !== '' ? (string) $invoice['payment_country'] : null;
        if ($payerCountry === null) {
            $metadata = json_decode((string) $this->db->fetchValue('SELECT `metadata` FROM `nx_transactions` WHERE `id` = ?', [$transactionId]), true);
            $payerCountry = is_array($metadata) && is_string($metadata['payer_country'] ?? null) ? $metadata['payer_country'] : null;
        }
        $result = $this->assessGiftCard($invoice, $payerCountry);
        $status = $result['score'] >= $this->reviewScore() ? self::STATUS_REVIEW : self::STATUS_CLEAR;
        $this->db->run(
            'UPDATE `nx_invoices` SET `fraud_score` = ?, `fraud_status` = ?, `fraud_reasons` = ?, `fraud_checked_at` = ? WHERE `id` = ? AND `fraud_status` IS NULL',
            [min(65535, $result['score']), $status, json_encode($result['reasons'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $this->clock->nowString(), $invoiceId],
        );
        if ($status === self::STATUS_REVIEW) {
            $this->logger->warning('Gift card purchase held for fraud review', ['invoice' => $invoiceId, 'score' => $result['score'], 'rules' => array_column($result['reasons'], 'rule')]);
            $this->notifyCustomer((int) $invoice['user_id'], 'gift_card_review', ['invoice_number' => (string) $invoice['number']]);
        }

        return $status === self::STATUS_REVIEW;
    }

    /**
     * @param array<string, mixed> $order
     * @return array{score: int, reasons: list<array{rule: string, points: int, detail: string}>}
     */
    public function assess(array $order): array
    {
        $invoice = $this->db->fetchOne('SELECT `id`, `payment_country`, `tax_country`, `billing_details` FROM `nx_invoices` WHERE `order_id` = ? ORDER BY `id` LIMIT 1', [(int) $order['id']]);
        $reference = new DateTimeImmutable((string) ($order['paid_at'] ?? $order['created_at']));
        $reasons = $this->commonReasons(
            (int) $order['user_id'],
            (int) $order['total'],
            (string) $order['currency'],
            new DateTimeImmutable((string) $order['created_at']),
            is_string($order['ip'] ?? null) && $order['ip'] !== '' ? $order['ip'] : null,
            $invoice !== null && is_string($invoice['payment_country']) && $invoice['payment_country'] !== '' ? $invoice['payment_country'] : null,
            $invoice !== null ? $this->billingCountry($invoice) : '',
            (int) $order['id'],
            null,
        );
        if ($invoice !== null && $this->paidWithCredit((int) $invoice['id'])) {
            $reasons = [...$reasons, ...$this->creditReasons((int) $order['user_id'], $reference)];
        }

        return ['score' => array_sum(array_column($reasons, 'points')), 'reasons' => $reasons];
    }

    /**
     * Assessment of a paid gift card purchase (the order rules that apply to
     * it; purchases have no IP address of their own and cannot be paid with
     * credit).
     *
     * @param array<string, mixed> $invoice
     * @return array{score: int, reasons: list<array{rule: string, points: int, detail: string}>}
     */
    public function assessGiftCard(array $invoice, ?string $payerCountry): array
    {
        $reasons = $this->commonReasons(
            (int) $invoice['user_id'],
            (int) $invoice['total'],
            (string) $invoice['currency'],
            new DateTimeImmutable((string) ($invoice['created_at'] ?? $this->clock->nowString())),
            null,
            $payerCountry,
            $this->billingCountry($invoice),
            null,
            (int) $invoice['id'],
        );

        return ['score' => array_sum(array_column($reasons, 'points')), 'reasons' => $reasons];
    }

    /**
     * Rules shared by orders and gift card purchases.
     *
     * @return list<array{rule: string, points: int, detail: string}>
     */
    private function commonReasons(int $userId, int $total, string $currency, DateTimeImmutable $at, ?string $ip, ?string $paymentCountry, string $billingCountry, ?int $orderId, ?int $giftCardInvoiceId): array
    {
        $reasons = [];
        $add = static function (string $rule, int $points, string $detail) use (&$reasons): void {
            $reasons[] = ['rule' => $rule, 'points' => $points, 'detail' => $detail];
        };
        $user = $this->users->find($userId);

        if ($user !== null) {
            $domain = mb_strtolower((string) substr(strrchr($user->email, '@') ?: '', 1));
            if ($domain !== '' && $this->isDisposable($domain)) {
                $add('disposable_email', 40, $domain);
            }
            $created = $user->attribute('created_at');
            $high = max(0, $this->settings->int('fraud.high_value_amount')) * 100;
            if (is_string($created) && new DateTimeImmutable($created) > $at->modify('-1 day') && $high > 0 && $total >= $high) {
                $add('new_account_high_value', 20, Money::format($total, $currency));
            }
            if (trim((string) $user->attribute('last_name')) === '' || trim((string) $user->attribute('country')) === '') {
                $add('incomplete_billing_details', 10, '');
            }
        }

        if ($paymentCountry !== null && $billingCountry !== '' && $billingCountry !== strtoupper($paymentCountry)) {
            $add('payment_country_mismatch', 25, $billingCountry . ' ≠ ' . strtoupper($paymentCountry));
        }

        $window = [$at->modify('-1 day')->format('Y-m-d H:i:s'), $at->format('Y-m-d H:i:s')];
        $recent = (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_orders` WHERE `user_id` = ? AND `created_at` BETWEEN ? AND ?', [$userId, ...$window])
            + (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_invoices` WHERE `user_id` = ? AND `type` = 'gift_card' AND `created_at` BETWEEN ? AND ?", [$userId, ...$window]);
        if ($recent > 3) {
            $add('many_orders', 15, (string) $recent);
        }

        if ($ip !== null) {
            $accounts = (int) $this->db->fetchValue('SELECT COUNT(DISTINCT `user_id`) FROM `nx_orders` WHERE `ip` = ? AND `user_id` <> ? AND `created_at` >= ?', [$ip, $userId, $at->modify('-30 days')->format('Y-m-d H:i:s')]);
            if ($accounts >= 2) {
                $add('shared_ip', 25, (string) $accounts);
            }
            $foreignDisputes = (int) $this->db->fetchValue(
                "SELECT COUNT(*) FROM `nx_transactions` t WHERE t.`type` = 'dispute' AND t.`user_id` <> ? AND t.`user_id` IN (SELECT o.`user_id` FROM `nx_orders` o WHERE o.`ip` = ?)",
                [$userId, $ip],
            );
            if ($foreignDisputes > 0) {
                $add('ip_with_chargebacks', 30, (string) $foreignDisputes);
            }
        }

        if ((int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_transactions` WHERE `user_id` = ? AND `type` = 'dispute'", [$userId]) > 0) {
            $add('previous_chargeback', 60, '');
        }
        $rejected = (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_orders` WHERE `user_id` = ? AND `id` <> ? AND `fraud_status` = 'rejected'", [$userId, $orderId ?? 0])
            + (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_invoices` WHERE `user_id` = ? AND `id` <> ? AND `type` = 'gift_card' AND `fraud_status` = 'rejected'", [$userId, $giftCardInvoiceId ?? 0]);
        if ($rejected > 0) {
            $add('previously_rejected', 60, '');
        }

        return $reasons;
    }

    /**
     * Orders paid with account credit: where did the credit come from?
     *
     * - credit funded within the last 7 days by a top-up whose payment
     *   country differs from its billing country, or by a redeemed gift card
     *   (+25, "credit_recently_funded");
     * - an account younger than 7 days paying with credit that comes from a
     *   top-up or a gift card (+15, "new_account_credit_payment").
     *
     * Credit from staff, referrals or refunds does not count.
     *
     * @return list<array{rule: string, points: int, detail: string}>
     */
    private function creditReasons(int $userId, DateTimeImmutable $at): array
    {
        $since = $at->modify('-' . self::CREDIT_WINDOW_DAYS . ' days')->format('Y-m-d H:i:s');
        $until = $at->format('Y-m-d H:i:s');
        $risky = [];
        $funded = false;
        foreach ($this->db->fetchAll(
            "SELECT l.`reference_type`, l.`reference_id`, l.`created_at`, i.`number`, i.`payment_country`, i.`tax_country`, i.`billing_details`, g.`last4`
               FROM `nx_credit_ledger` l
          LEFT JOIN `nx_invoices` i ON l.`reference_type` = 'invoice' AND i.`id` = l.`reference_id` AND i.`type` = 'credit'
          LEFT JOIN `nx_gift_cards` g ON l.`reference_type` = 'gift_card' AND g.`id` = l.`reference_id`
              WHERE l.`user_id` = ? AND l.`amount` > 0 AND (i.`id` IS NOT NULL OR g.`id` IS NOT NULL)
              ORDER BY l.`id`",
            [$userId],
        ) as $row) {
            if ((string) $row['created_at'] > $until) {
                continue; // after the payment: cannot have paid for it
            }
            $funded = true;
            if ((string) $row['created_at'] < $since) {
                continue;
            }
            if ($row['reference_type'] === 'gift_card') {
                $risky[] = 'gift card ****' . (string) $row['last4'];
                continue;
            }
            $payment = strtoupper(trim((string) ($row['payment_country'] ?? '')));
            $billing = $this->billingCountry($row);
            if ($payment !== '' && $billing !== '' && $payment !== $billing) {
                $risky[] = sprintf('top-up %s: %s ≠ %s', (string) $row['number'], $billing, $payment);
            }
        }

        $reasons = [];
        if ($risky !== []) {
            $reasons[] = ['rule' => 'credit_recently_funded', 'points' => 25, 'detail' => mb_substr(implode(', ', array_unique($risky)), 0, 200)];
        }
        $created = $this->users->find($userId)?->attribute('created_at');
        if ($funded && is_string($created) && new DateTimeImmutable($created) > $at->modify('-' . self::CREDIT_WINDOW_DAYS . ' days')) {
            $reasons[] = ['rule' => 'new_account_credit_payment', 'points' => 15, 'detail' => ''];
        }

        return $reasons;
    }

    private function paidWithCredit(int $invoiceId): bool
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM `nx_transactions` WHERE `invoice_id` = ? AND `gateway` = 'credit' AND `type` = 'payment' AND `status` = 'completed'",
            [$invoiceId],
        ) > 0;
    }

    /**
     * The country the invoice was billed to: its tax country, else the
     * country of the billing address snapshot.
     *
     * @param array<string, mixed> $invoice
     */
    private function billingCountry(array $invoice): string
    {
        $billing = strtoupper(trim((string) ($invoice['tax_country'] ?? '')));
        if ($billing === '') {
            $snapshot = json_decode((string) ($invoice['billing_details'] ?? ''), true);
            $billing = is_array($snapshot) ? strtoupper(trim((string) ($snapshot['country'] ?? ''))) : '';
        }

        return $billing;
    }

    /**
     * Staff decision on a held order.
     *
     * @return bool false when the order is not waiting for review
     */
    public function decide(int $orderId, bool $approve, int $staffId): bool
    {
        $updated = $this->db->run(
            "UPDATE `nx_orders` SET `fraud_status` = ?, `fraud_reviewed_by` = ?, `fraud_reviewed_at` = ? WHERE `id` = ? AND `fraud_status` = 'review'",
            [$approve ? self::STATUS_APPROVED : self::STATUS_REJECTED, $staffId, $this->clock->nowString(), $orderId],
        )->rowCount();
        if ($updated === 0) {
            return false;
        }
        if ($approve) {
            $this->jobs->dispatch(InvoiceService::JOB_FULFIL_ORDER, ['order_id' => $orderId], InvoiceService::JOB_FULFIL_ORDER . ':' . $orderId . ':approved');
        }

        return true;
    }

    /**
     * Staff decision on a held gift card purchase: approved, the code is
     * issued and e-mailed now (in the same transaction); rejected, it is
     * never issued (staff refund the payment).
     *
     * @return bool false when the purchase is not waiting for review
     */
    public function decideGiftCard(int $invoiceId, bool $approve, int $staffId): bool
    {
        return $this->db->transaction(function () use ($invoiceId, $approve, $staffId): bool {
            $invoice = $this->db->fetchOne("SELECT * FROM `nx_invoices` WHERE `id` = ? AND `type` = 'gift_card' FOR UPDATE", [$invoiceId]);
            if ($invoice === null || $invoice['fraud_status'] !== self::STATUS_REVIEW || $invoice['status'] !== InvoiceRepository::STATUS_PAID) {
                return false;
            }
            $this->db->update('nx_invoices', [
                'fraud_status' => $approve ? self::STATUS_APPROVED : self::STATUS_REJECTED,
                'fraud_reviewed_by' => $staffId,
                'fraud_reviewed_at' => $this->clock->nowString(),
            ], ['id' => $invoiceId]);
            if ($approve) {
                $this->giftCards->issueForInvoice($invoice);
            }

            return true;
        });
    }

    /**
     * @return list<array<string, mixed>> orders waiting for review and the latest decisions
     */
    public function queue(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT o.*, u.`email`, u.`first_name`, u.`last_name`, u.`company` FROM `nx_orders` o JOIN `nx_users` u ON u.`id` = o.`user_id`
             WHERE o.`fraud_status` IN ('review', 'approved', 'rejected') AND (o.`fraud_status` = 'review' OR o.`fraud_reviewed_at` >= ?)
             ORDER BY o.`fraud_status` = 'review' DESC, o.`id` DESC LIMIT 200",
            [$this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s')],
        );

        return self::withReasons($rows);
    }

    /**
     * @return list<array<string, mixed>> gift card purchases waiting for review and the latest decisions
     */
    public function giftCardQueue(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT i.`id`, i.`number`, i.`user_id`, i.`total`, i.`currency`, i.`status`, i.`paid_at`, i.`created_at`, i.`payment_country`, i.`fraud_score`, i.`fraud_status`, i.`fraud_reasons`, i.`fraud_reviewed_at`,
                    u.`email`, u.`first_name`, u.`last_name`, u.`company`
               FROM `nx_invoices` i JOIN `nx_users` u ON u.`id` = i.`user_id`
              WHERE i.`type` = 'gift_card' AND i.`fraud_status` IN ('review', 'approved', 'rejected') AND (i.`fraud_status` = 'review' OR i.`fraud_reviewed_at` >= ?)
              ORDER BY i.`fraud_status` = 'review' DESC, i.`id` DESC LIMIT 200",
            [$this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s')],
        );

        return self::withReasons($rows);
    }

    public function isDisposable(string $domain): bool
    {
        if ($this->disposable === null) {
            $lines = is_file($this->listFile) ? (file($this->listFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
            $custom = preg_split('/[\s,;]+/', $this->settings->string('fraud.blocked_email_domains')) ?: [];
            $this->disposable = array_values(array_unique(array_filter(array_map(
                static fn (string $line): string => mb_strtolower(trim($line)),
                [...$lines, ...$custom],
            ), static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#'))));
        }
        $domain = mb_strtolower(trim($domain, ". \t"));
        foreach ($this->disposable as $listed) {
            if ($domain === $listed || str_ends_with($domain, '.' . $listed)) {
                return true;
            }
        }

        return false;
    }

    private function reviewScore(): int
    {
        return max(1, $this->settings->int('fraud.review_score') ?: 50);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function withReasons(array $rows): array
    {
        foreach ($rows as &$row) {
            $reasons = json_decode((string) ($row['fraud_reasons'] ?? '[]'), true);
            $row['reasons'] = is_array($reasons) ? $reasons : [];
        }

        return $rows;
    }

    /**
     * @param array<string, string> $variables
     */
    private function notifyCustomer(int $userId, string $template, array $variables): void
    {
        $user = $this->users->find($userId);
        if ($user === null) {
            return;
        }
        $this->mailer->queue($user->email, $user->displayName(), $template, ['name' => $user->displayName()] + $variables, (string) ($user->attribute('language') ?? 'en') ?: 'en');
    }
}
