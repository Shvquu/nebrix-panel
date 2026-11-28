<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * A permanent bundle lasts only as long as its services: the order items
 * covered by a bundle keep the bundle and the part of their renewal
 * discount it gives, services keep that part of their renewal price. When
 * another service of the same bundle ends, the next renewal is invoiced
 * without it (InvoiceService::createRenewal()). Additive only; services of
 * earlier orders keep their price (0 = no bundle part known).
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $this->addColumn($db, 'nx_order_items', 'bundle_id', "INT UNSIGNED NULL COMMENT 'bundle of the order that covers this item'");
        $this->addColumn($db, 'nx_order_items', 'bundle_recurring', "BIGINT NOT NULL DEFAULT 0 COMMENT 'part of recurring_discount given by a permanent bundle'");
        $this->addColumn($db, 'nx_services', 'bundle_discount', "BIGINT NOT NULL DEFAULT 0 COMMENT 'part of the renewal discount given by a permanent bundle (ends when another service of the bundle ends)'");
    }

    private function addColumn(Connection $db, string $table, string $column, string $definition): void
    {
        $exists = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        );
        if ($exists === 0) {
            $db->run(sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition));
        }
    }
};
