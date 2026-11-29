<?php

declare(strict_types=1);

/*
 * Customer dashboard and service list (see DOCUMENTATION/DASHBOARD.md).
 */
return [
    'dashboard.sparklines' => ['group' => 'dashboard', 'type' => 'bool', 'default' => true, 'label' => 'Show mini graphs (CPU and memory of the last hour) on service cards', 'help' => 'Servers use the cached resource graph data of Proxmox. Game servers: the panel reads the live values from Pterodactyl at most every 3 minutes per server while customers view their services.'],
    'dashboard.upcoming_days' => ['group' => 'dashboard', 'type' => 'int', 'default' => 45, 'label' => 'Upcoming payments: show renewals due within … days', 'rules' => 'required|int|min:7|max:120', 'help' => 'Open invoices are always listed. Renewals without an invoice yet are estimated from the price of the next term and the booked add-ons.'],
];
