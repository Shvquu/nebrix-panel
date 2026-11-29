<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * "Play now" section of game servers: per game the status query protocol
 * (Minecraft Server List Ping or Steam A2S_INFO) and the offset of the
 * query port from the game port (e.g. +1 for Valheim). Additive only;
 * games without a protocol are not queried.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_games' AND COLUMN_NAME = 'query_protocol'");
        if ($exists === 0) {
            $db->run("ALTER TABLE `nx_games`
                ADD COLUMN `query_protocol` VARCHAR(20) NULL COMMENT 'minecraft (Server List Ping) or source (A2S_INFO); NULL = no query' AFTER `startup_notes`,
                ADD COLUMN `query_port_offset` SMALLINT NOT NULL DEFAULT 0 COMMENT 'query port = game port + offset' AFTER `query_protocol`");
        }
    }
};
