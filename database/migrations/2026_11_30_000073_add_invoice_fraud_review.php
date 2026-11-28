<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Fraud check of paid gift card purchases: score, reasons and the staff
 * decision on the purchase invoice (a held code is issued only after
 * approval). Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_invoices' AND COLUMN_NAME = 'fraud_status'");
        if ($exists === 0) {
            $db->run("ALTER TABLE `nx_invoices`
                ADD COLUMN `fraud_score` SMALLINT UNSIGNED NULL,
                ADD COLUMN `fraud_status` VARCHAR(20) NULL COMMENT 'gift cards: clear | review | approved | rejected',
                ADD COLUMN `fraud_reasons` TEXT NULL COMMENT 'JSON list of matched rules',
                ADD COLUMN `fraud_checked_at` DATETIME NULL,
                ADD COLUMN `fraud_reviewed_by` BIGINT UNSIGNED NULL,
                ADD COLUMN `fraud_reviewed_at` DATETIME NULL,
                ADD KEY `idx_nx_invoices_fraud` (`fraud_status`)");
        }
    }
};
