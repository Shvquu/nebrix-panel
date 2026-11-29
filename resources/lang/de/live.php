<?php

declare(strict_types=1);

/*
 * German texts of the live area: live status (server-sent events), task
 * progress, game server console, "Play now" section and the mod/plugin
 * installer.
 */
return [
    // Live status
    'The status has changed. Reload the page' => 'Der Status hat sich geändert. Seite neu laden',
    'Online' => 'Online',
    'Offline' => 'Offline',
    'Starting …' => 'Startet …',
    'Stopping …' => 'Stoppt …',
    'Waiting for the setup to start' => 'Die Einrichtung startet in Kürze',
    'The backup is being restored' => 'Das Backup wird wiederhergestellt',
    'Your server is being reinstalled' => 'Ihr Server wird neu installiert',
    'Your service is being reinstalled' => 'Ihr Dienst wird neu installiert',
    'Your server is being set up' => 'Ihr Server wird eingerichtet',
    'Your service is being set up' => 'Ihr Dienst wird eingerichtet',
    'A snapshot is being created' => 'Ein Snapshot wird erstellt',
    'The server is being reset to a snapshot' => 'Der Server wird auf einen Snapshot zurückgesetzt',
    'A snapshot is being deleted' => 'Ein Snapshot wird gelöscht',
    'Package change: waiting for the payment' => 'Paketwechsel: Die Zahlung steht noch aus',
    'Package change scheduled for the end of the term' => 'Paketwechsel zum Ende der Laufzeit geplant',
    'The package is being changed' => 'Das Paket wird umgestellt',

    // Task progress (phases)
    'A backup is being created' => 'Ein Backup wird erstellt',
    'Removing the old installation' => 'Alte Installation wird entfernt',
    'Copying the template' => 'Vorlage wird kopiert',
    'Creating the container' => 'Container wird erstellt',
    'Configuring the server' => 'Server wird konfiguriert',
    'Starting the server' => 'Server wird gestartet',
    'Stopping the server' => 'Server wird gestoppt',
    'Resetting the server' => 'Server wird zurückgesetzt',
    'Finishing' => 'Abschluss',
    'Restoring the backup' => 'Backup wird eingespielt',
    'Applying the server configuration' => 'Serverkonfiguration wird angewendet',
    'Applying the new resources' => 'Neue Ressourcen werden angewendet',
    'In progress' => 'In Bearbeitung',
    'Queued' => 'In der Warteschlange',

    // Settings
    'Live status & game servers' => 'Live-Status & Gameserver',
    'Live status via server-sent events' => 'Live-Status über Server-Sent Events',
    'Each open stream holds a PHP worker for up to the stream duration. Switch off when the web server has few workers; pages then poll the status instead.' => 'Jeder offene Stream belegt einen PHP-Worker für bis zu die Stream-Dauer. Schalten Sie die Funktion ab, wenn der Webserver nur wenige Worker hat; die Seiten fragen den Status dann in Abständen ab.',
    'Duration of one live stream (seconds)' => 'Dauer eines Live-Streams (Sekunden)',
    'The browser reconnects afterwards. Keep it below the timeouts of the web server and reverse proxy.' => 'Danach verbindet sich der Browser neu. Halten Sie den Wert unter den Timeouts von Webserver und Reverse Proxy.',
    'Polling interval without live streams (seconds)' => 'Abfrageintervall ohne Live-Stream (Sekunden)',
    'Open live streams per user (browser tabs)' => 'Offene Live-Streams pro Benutzer (Browser-Tabs)',
    'Further tabs poll the status instead.' => 'Weitere Tabs fragen den Status stattdessen in Abständen ab.',
];
