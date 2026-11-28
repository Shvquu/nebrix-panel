<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * nx_referrals.reviewed_by / reviewed_at: a referral cleared by staff after
 * a review is not held again by the self-referral checks. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        foreach (['reviewed_by' => 'BIGINT UNSIGNED NULL', 'reviewed_at' => 'DATETIME NULL'] as $column => $definition) {
            $exists = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_referrals' AND COLUMN_NAME = ?",
                [$column],
            );
            if ($exists === 0) {
                $db->run(sprintf('ALTER TABLE `nx_referrals` ADD COLUMN `%s` %s', $column, $definition));
            }
        }
    }
};
