<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Deleting and archiving products (Admin → Products → Delete):
 *
 * - nx_products.archived_at: set when a product that is (or was) in use is
 *   archived instead of deleted. The row stays, so orders, invoices,
 *   services, renewals and package changes keep working; an archived
 *   product can no longer be ordered and is hidden in the administration.
 * - Indexes on the product columns of nx_service_changes: the usage check
 *   before a deletion looks up the changes from and to a product.
 *
 * Additive only (a new nullable column and indexes; no data is changed).
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_products' AND COLUMN_NAME = 'archived_at'",
        );
        if ($exists === 0) {
            $db->run("ALTER TABLE `nx_products` ADD COLUMN `archived_at` DATETIME NULL COMMENT 'archived (in use, cannot be ordered any more); NULL = in the catalog' AFTER `sort_order`");
        }
        $this->addIndex($db, 'nx_products', 'idx_nx_products_archived', '(`archived_at`)');
        $this->addIndex($db, 'nx_service_changes', 'idx_nx_service_changes_from_product', '(`from_product_id`)');
        $this->addIndex($db, 'nx_service_changes', 'idx_nx_service_changes_to_product', '(`to_product_id`)');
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
