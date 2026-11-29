<?php

declare(strict_types=1);

/*
 * Customer dashboard and service list (see DOCUMENTATION/DASHBOARD.md).
 */
return [
    'dashboard.sparklines' => ['group' => 'dashboard', 'type' => 'bool', 'default' => true, 'label' => 'Show mini graphs (CPU and memory of the last hour) on service cards', 'help' => 'Servers use the cached resource graph data of Proxmox. Game servers: the panel reads the live values from Pterodactyl at most every 3 minutes per server while customers view their services.'],
];
