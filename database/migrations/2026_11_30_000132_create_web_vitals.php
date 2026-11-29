<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Web Vitals of real visitors as daily histograms per page type and metric
 * (Nebrix\Performance\WebVitals): only counts per value range – no single
 * measurements, addresses, user IDs or URLs. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_web_vitals` (
            `day` DATE NOT NULL,
            `page` VARCHAR(120) NOT NULL COMMENT 'route pattern, e.g. /services/{id}',
            `metric` VARCHAR(8) NOT NULL COMMENT 'lcp, inp, cls, ttfb, fid',
            `bucket` TINYINT UNSIGNED NOT NULL COMMENT 'value range (WebVitals::bounds())',
            `samples` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`day`, `page`, `metric`, `bucket`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
