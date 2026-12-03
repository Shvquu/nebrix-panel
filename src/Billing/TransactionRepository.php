<?php

declare(strict_types=1);

namespace Nebrix\Billing;

use Nebrix\Database\Connection;

/**
 * Payments and refunds of a customer account (nx_transactions) as the
 * customer area lists them: the transactions page and the finance widget
 * of the dashboard. Read-only; every query is scoped to one user.
 */
class TransactionRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * The newest transactions of the account with the number of the invoice
     * they belong to (only invoices of the same account).
     *
     * @return list<array<string, mixed>>
     */
    public function recentForUser(int $userId, int $limit, int $offset = 0): array
    {
        return $this->db->fetchAll(
            'SELECT t.`id`, t.`invoice_id`, t.`gateway`, t.`type`, t.`status`, t.`amount`, t.`currency`, t.`created_at`, i.`number` AS invoice_number
               FROM `nx_transactions` t LEFT JOIN `nx_invoices` i ON i.`id` = t.`invoice_id` AND i.`user_id` = t.`user_id`
              WHERE t.`user_id` = ? ORDER BY t.`id` DESC LIMIT ? OFFSET ?',
            [$userId, max(1, $limit), max(0, $offset)],
        );
    }

    public function countForUser(int $userId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_transactions` WHERE `user_id` = ?', [$userId]);
    }
}
