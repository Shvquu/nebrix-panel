<?php

declare(strict_types=1);

/*
 * Interface frame of the customer and admin areas: navigation, notification
 * center. Shown in Admin → Settings → System (group "Interface").
 */
return [
    'shell.prefetch' => ['group' => 'shell', 'type' => 'bool', 'default' => true, 'label' => 'Load pages in advance when the pointer rests on a link', 'help' => 'Uses speculation rules (Chromium-based browsers). Only menu pages and list/detail pages without calls to integrations – never downloads, exports, actions or sign-out. Off on slow connections and with data saving.'],
];
