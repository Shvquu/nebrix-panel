<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * Time a customer dismissed the onboarding checklist of the dashboard.
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_dashboard_preferences' AND COLUMN_NAME = 'onboarding_dismissed_at'",
        );
        if ($exists === 0) {
            $db->run('ALTER TABLE `nx_dashboard_preferences` ADD COLUMN `onboarding_dismissed_at` DATETIME NULL AFTER `layout`');
        }
    }
};
