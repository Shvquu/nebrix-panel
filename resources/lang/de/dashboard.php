<?php

declare(strict_types=1);

/*
 * German texts of the customer dashboard area (dashboard widgets, service
 * cards and list, mini graphs, service labels, onboarding, payments
 * timeline, spending chart, bulk actions). Customers are addressed with "Sie".
 */
return [
    // ------------------------------------------------------- service cards
    'Display' => 'Darstellung',
    'Cards' => 'Karten',
    'Table' => 'Tabelle',
    'SSH' => 'SSH',
    'SSH command' => 'SSH-Befehl',
    'IPv4' => 'IPv4',
    'IPv6' => 'IPv6',
    'today' => 'heute',
    'in :count day|in :count days' => 'in :count Tag|in :count Tagen',
    'Copy :what' => ':what kopieren',
    'Shared by :owner' => 'Geteilt von :owner',
    'Copied to the clipboard.' => 'In die Zwischenablage kopiert.',
    'Copying failed. Please select the text and copy it manually.' => 'Kopieren fehlgeschlagen. Bitte markieren Sie den Text und kopieren Sie ihn manuell.',

    // --------------------------------------------------------- mini graphs
    'RAM' => 'RAM',
    'Live values are currently unavailable.' => 'Live-Werte sind derzeit nicht verfügbar.',
    'Values are being collected …' => 'Werte werden gesammelt …',
    ':what of the last hour: now :now %, maximum :max %' => ':what der letzten Stunde: aktuell :now %, maximal :max %',
    'Customer dashboard' => 'Kunden-Dashboard',
    'Show mini graphs (CPU and memory of the last hour) on service cards' => 'Mini-Graphen (CPU und Arbeitsspeicher der letzten Stunde) auf den Dienstkarten anzeigen',
    'Servers use the cached resource graph data of Proxmox. Game servers: the panel reads the live values from Pterodactyl at most every 3 minutes per server while customers view their services.' => 'Server verwenden die zwischengespeicherten Ressourcengraphen aus Proxmox. Gameserver: Das Panel liest die Live-Werte aus Pterodactyl höchstens alle 3 Minuten je Server, während Kunden ihre Dienste ansehen.',
];
