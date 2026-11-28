<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * The periods in which a partner was suspended (nx_partner_suspensions).
 * Invoices paid in such a period earn no commission, also after the partner
 * was reactivated. Partners suspended now get an open period starting with
 * their last suspension in the audit log (or the last change of their row
 * when the audit log has none). Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_partner_suspensions` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `partner_id` BIGINT UNSIGNED NOT NULL,
            `suspended_at` DATETIME NOT NULL,
            `suspended_by` BIGINT UNSIGNED NULL,
            `reactivated_at` DATETIME NULL,
            `reactivated_by` BIGINT UNSIGNED NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_partner_suspensions_partner` (`partner_id`, `suspended_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        foreach ($db->fetchAll("SELECT `user_id`, `updated_at` FROM `nx_partners` WHERE `status` = 'suspended'") as $partner) {
            $open = $db->fetchValue('SELECT `id` FROM `nx_partner_suspensions` WHERE `partner_id` = ? AND `reactivated_at` IS NULL', [(int) $partner['user_id']]);
            if ($open !== null) {
                continue;
            }
            $since = $db->fetchValue(
                "SELECT MAX(`created_at`) FROM `nx_audit_log` WHERE `action` = 'partner.status_changed' AND `target_type` = 'user' AND `target_id` = ?
                    AND JSON_UNQUOTE(JSON_EXTRACT(`details`, '$.status')) = 'suspended'",
                [(string) $partner['user_id']],
            );
            $db->insert('nx_partner_suspensions', [
                'partner_id' => (int) $partner['user_id'],
                'suspended_at' => is_string($since) && $since !== '' ? $since : (string) $partner['updated_at'],
            ]);
        }
    }
};
