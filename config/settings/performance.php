<?php

declare(strict_types=1);

/*
 * Performance: cache of the website catalog. Shown in Admin → Settings →
 * System (group "performance").
 */
return [
    'performance.catalog_cache_seconds' => ['group' => 'performance', 'type' => 'int', 'default' => 300, 'label' => 'Cache the website catalog and prices for up to … seconds (0 = off)', 'help' => 'Products, prices, promotions and sales of the public website are prepared once and reused. Every change to products, prices, stock, promotions, sales, games or the tax settings is detected on the next page view, and the cache ends when a promotion or sale starts or ends – visitors never see an outdated price. Orders always calculate live.', 'rules' => 'required|int|min:0|max:3600'],
];
