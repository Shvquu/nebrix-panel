<?php

declare(strict_types=1);

namespace Nebrix\Billing;

use Nebrix\Database\Connection;

/**
 * Payments and refunds of a customer account (nx_transactions) for the
 * customer area: the paginated list behind the menu entry "Transactions"
 * and the short list of the dashboard. Rows are always limited to the
 * account's own user_id; the invoice number is joined only when the
 * invoice belongs to the same account.
 */
final class TransactionRepository
{
    public const TYPES = ['payment', 'refund'];

    private const COLUMNS = 't.`id`, t.`invoice_id`, t.`gateway`, t.`type`, t.`status`, t.`amount`, t.`currency`, t.`created_at`, i.`number` AS invoice_number';

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * One page of the account's transactions, optionally of one type
     * (payment | refund), newest first, with the number of rows per type.
     *
     * @return array{items: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    public function paginateForUser(int $userId, ?string $type, int $page, int $perPage = 25): array
    {
        $type = in_array($type, self::TYPES, true) ? $type : null;
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $counts = ['payment' => 0, 'refund' => 0];
        foreach ($this->db->fetchAll('SELECT `type`, COUNT(*) AS c FROM `nx_transactions` WHERE `user_id` = ? GROUP BY `type`', [$userId]) as $row) {
            $counts[(string) $row['type']] = (int) $row['c'];
        }
        $total = $type === null ? array_sum($counts) : $counts[$type];

        $items = $total === 0 ? [] : $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . '
               FROM `nx_transactions` t LEFT JOIN `nx_invoices` i ON i.`id` = t.`invoice_id` AND i.`user_id` = t.`user_id`
              WHERE t.`user_id` = ?' . ($type !== null ? ' AND t.`type` = ?' : '') . '
              ORDER BY t.`id` DESC LIMIT ? OFFSET ?',
            $type !== null ? [$userId, $type, $perPage, ($page - 1) * $perPage] : [$userId, $perPage, ($page - 1) * $perPage],
        );

        return ['items' => $items, 'total' => $total, 'counts' => $counts];
    }

    /**
     * The newest transactions of the account (dashboard finance card).
     *
     * @return list<array<string, mixed>>
     */
    public function recentForUser(int $userId, int $limit = 3): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . '
               FROM `nx_transactions` t LEFT JOIN `nx_invoices` i ON i.`id` = t.`invoice_id` AND i.`user_id` = t.`user_id`
              WHERE t.`user_id` = ? ORDER BY t.`id` DESC LIMIT ?',
            [$userId, max(1, min(50, $limit))],
        );
    }
}
