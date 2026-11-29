<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Indexes for the command palette (Ctrl+K): prefix searches over customer
 * names and companies, service names, host names, IP addresses and ticket
 * subjects stay index lookups with many customers.
 *
 * nx_services.search_host is a virtual generated column (host name or
 * domain from the order options in `config`), so it needs no backfill and
 * is never written by the application. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        if (!$this->hasColumn($db, 'nx_services', 'search_host')) {
            $db->run("ALTER TABLE `nx_services` ADD COLUMN `search_host` VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
                GENERATED ALWAYS AS (LEFT(JSON_UNQUOTE(COALESCE(JSON_EXTRACT(`config`, '$._options.hostname'), JSON_EXTRACT(`config`, '$._options.domain'))), 190)) VIRTUAL
                COMMENT 'host name or domain from the order options (search only)'");
        }

        $indexes = [
            ['nx_users', 'idx_nx_users_last_name', '`last_name`'],
            ['nx_users', 'idx_nx_users_first_name', '`first_name`'],
            ['nx_users', 'idx_nx_users_company', '`company`'],
            ['nx_services', 'idx_nx_services_name', '`name`'],
            ['nx_services', 'idx_nx_services_search_host', '`search_host`'],
            ['nx_ip_addresses', 'idx_nx_ip_addresses_address', '`address`'],
            ['nx_tickets', 'idx_nx_tickets_subject', '`subject`'],
        ];
        foreach ($indexes as [$table, $name, $columns]) {
            if (!$this->hasIndex($db, $table, $name)) {
                $db->run(sprintf('ALTER TABLE `%s` ADD KEY `%s` (%s)', $table, $name, $columns));
            }
        }
    }

    private function hasColumn(Connection $db, string $table, string $column): bool
    {
        return (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        ) > 0;
    }

    private function hasIndex(Connection $db, string $table, string $index): bool
    {
        return (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$table, $index],
        ) > 0;
    }
};
