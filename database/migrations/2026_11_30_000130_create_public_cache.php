<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Cache of public, recomputable data (website catalog with prices) for the
 * database driver of Nebrix\Cache\CacheStore. Unencrypted – it only ever
 * holds what the public website shows. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_public_cache` (
            `cache_key` CHAR(64) NOT NULL COMMENT 'SHA-256 of the key',
            `payload` MEDIUMBLOB NOT NULL COMMENT 'compressed, serialized array (public data only)',
            `expires_at` DATETIME NOT NULL,
            PRIMARY KEY (`cache_key`),
            KEY `idx_nx_public_cache_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
