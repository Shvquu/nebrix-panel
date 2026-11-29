<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * Live status streams: the time a stream took its slot. A newer stream of
 * the same browser tab may take the slot over only when the slot is a few
 * seconds old, so repeated requests for one tab cannot hold more and more
 * PHP workers. Existing rows keep NULL (no restriction). Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_live_streams' AND COLUMN_NAME = 'acquired_at'",
        );
        if ($exists === 0) {
            $db->run('ALTER TABLE `nx_live_streams` ADD COLUMN `acquired_at` DATETIME NULL AFTER `token`');
        }
    }
};
