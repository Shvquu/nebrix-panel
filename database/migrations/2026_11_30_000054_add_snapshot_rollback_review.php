<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * Snapshot rollbacks reconcile the guest configuration with the panel
 * afterwards (package and assigned addresses): the task records its phase,
 * whether the guest is started again, and whether staff must check the
 * server because the configuration could not be reconciled (the guest then
 * stays stopped). Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_server_snapshot_tasks' AND COLUMN_NAME = 'needs_review'");
        if ($exists === 0) {
            $db->run("ALTER TABLE `nx_server_snapshot_tasks`
                ADD COLUMN `phase` VARCHAR(12) NULL COMMENT 'rollback: rollback, stop, reconciled' AFTER `status`,
                ADD COLUMN `restart` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'rollback: start the guest again afterwards' AFTER `phase`,
                ADD COLUMN `needs_review` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'rollback: configuration not reconciled, guest kept stopped' AFTER `error`,
                ADD COLUMN `reviewed_by` BIGINT UNSIGNED NULL AFTER `needs_review`,
                ADD COLUMN `reviewed_at` DATETIME NULL AFTER `reviewed_by`,
                ADD KEY `idx_nx_server_snapshot_tasks_review` (`service_id`, `needs_review`),
                ADD CONSTRAINT `fk_nx_server_snapshot_tasks_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL");
        }
    }
};
