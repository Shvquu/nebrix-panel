<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Newsletter sign-up requests are kept apart from the proof of consent:
 * a request (language, source, the text shown, time and shortened IP
 * address) is stored in the pending_* columns next to the confirmation
 * token and only becomes the subscriber's proof when the link is
 * confirmed. Until then a request – e.g. by a stranger for an address that
 * unsubscribed – changes nothing of the existing record. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $columns = [
            'pending_locale' => "VARCHAR(5) NULL COMMENT 'language of the open sign-up request'",
            'pending_source' => "VARCHAR(20) NULL COMMENT 'source of the open sign-up request (website, account)'",
            'pending_consent_text' => "VARCHAR(500) NULL COMMENT 'text agreed to in the open sign-up request'",
            'pending_requested_at' => 'DATETIME NULL',
            'pending_requested_ip' => "VARCHAR(45) NULL COMMENT 'truncated (IPv4 /24, IPv6 /48)'",
        ];
        foreach ($columns as $column => $definition) {
            $exists = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['nx_newsletter_subscribers', $column],
            );
            if ($exists === 0) {
                $db->run('ALTER TABLE `nx_newsletter_subscribers` ADD COLUMN `' . $column . '` ' . $definition);
            }
        }

        // The prune task looks up expired requests of every status.
        $index = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            ['nx_newsletter_subscribers', 'idx_nx_newsletter_subscribers_expiry'],
        );
        if ($index === 0) {
            $db->run('ALTER TABLE `nx_newsletter_subscribers` ADD KEY `idx_nx_newsletter_subscribers_expiry` (`confirm_expires_at`)');
        }
    }
};
