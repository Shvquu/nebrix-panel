<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Indexes for queries of the hot pages that scanned whole tables:
 *
 * - nx_transactions: the revenue figures of the admin dashboard (completed
 *   payments/refunds per currency, optionally since the start of the month)
 *   read every row; the covering index answers them from the index alone.
 *
 * Additive only (CREATE INDEX does not change data).
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $this->addIndex($db, 'nx_transactions', 'idx_nx_transactions_revenue', '(`status`, `currency`, `created_at`, `gateway`, `type`, `amount`)');
    }

    private function addIndex(Connection $db, string $table, string $name, string $columns): void
    {
        $exists = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$table, $name],
        );
        if ($exists === 0) {
            $db->run(sprintf('ALTER TABLE `%s` ADD KEY `%s` %s', $table, $name, $columns));
        }
    }
};
