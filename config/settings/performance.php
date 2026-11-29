<?php

declare(strict_types=1);

/*
 * Performance: cache of the website catalog and the Web Vitals measurement
 * of real visitors (RUM). Shown in Admin → Settings → System (group
 * "performance").
 */
return [
    'performance.rum_enabled' => ['group' => 'performance', 'type' => 'bool', 'default' => true, 'label' => 'Measure the loading speed of real page views in the customer area and the administration', 'help' => 'A small script measures LCP, CLS, INP and TTFB of a sample of page views of signed-in users and sends them without cookies or identifiers. Only daily counts per page type are stored (Admin → Performance) – no addresses, users or URLs.'],
    'performance.rum_website' => ['group' => 'performance', 'type' => 'bool', 'default' => false, 'label' => 'Also measure the public website and visitors who are not signed in', 'help' => 'Off by default. The measurement sets no cookies and stores no personal data; have your privacy policy checked before you switch it on.'],
    'performance.rum_sample_percent' => ['group' => 'performance', 'type' => 'int', 'default' => 10, 'label' => 'Share of page views that are measured (percent)', 'rules' => 'required|int|min:1|max:100'],
    'performance.catalog_cache_seconds' => ['group' => 'performance', 'type' => 'int', 'default' => 300, 'label' => 'Cache the website catalog and prices for up to … seconds (0 = off)', 'help' => 'Products, prices, promotions and sales of the public website are prepared once and reused. Every change to products, prices, stock, promotions, sales, games or the tax settings is detected on the next page view, and the cache ends when a promotion or sale starts or ends – visitors never see an outdated price. Orders always calculate live.', 'rules' => 'required|int|min:0|max:3600'],
];
