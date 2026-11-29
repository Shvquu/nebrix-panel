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

    // Game server console
    'Server console' => 'Server-Konsole',
    'Open server console' => 'Server-Konsole öffnen',
    'Show server log' => 'Server-Log anzeigen',
    'Console output' => 'Konsolenausgabe',
    'The console needs JavaScript.' => 'Die Konsole benötigt JavaScript.',
    'Command' => 'Befehl',
    'Enter a command, e.g. say Hello' => 'Befehl eingeben, z. B. say Hallo',
    'Send' => 'Senden',
    'Restart' => 'Neu starten',
    'Stop' => 'Stoppen',
    'Kill' => 'Hart beenden',
    'Stop the server?' => 'Server stoppen?',
    'Kill the server process? Unsaved data is lost.' => 'Serverprozess hart beenden? Nicht gespeicherte Daten gehen verloren.',
    'Commands are sent to the server console and recorded in the activity log.' => 'Befehle werden an die Server-Konsole gesendet und im Aktivitätsprotokoll festgehalten.',
    'You can read the log. Sending commands needs the permission to manage the service.' => 'Sie können das Log lesen. Zum Senden von Befehlen benötigen Sie die Berechtigung, den Dienst zu verwalten.',
    'Connection lost – reconnecting …' => 'Verbindung unterbrochen – verbinde neu …',
    'You can only read the log of this server.' => 'Sie können das Log dieses Servers nur lesen.',
    'The command was not sent (one line, at most 500 characters).' => 'Der Befehl wurde nicht gesendet (eine Zeile, höchstens 500 Zeichen).',
    'Too many commands. Please wait a moment.' => 'Zu viele Befehle. Bitte warten Sie einen Moment.',
    'The console session has ended. Please reconnect.' => 'Die Konsolensitzung ist beendet. Bitte verbinden Sie sich neu.',
    'Enables live status, power actions, backups, the server console and the mod installer in the customer panel. Works with Pterodactyl 1.x and 2.x; stored encrypted.' => 'Ermöglicht Live-Status, Power-Aktionen, Backups, die Server-Konsole und den Mod-Installer im Kundenbereich. Funktioniert mit Pterodactyl 1.x und 2.x; wird verschlüsselt gespeichert.',
    'Game server console: commands and power signals per user and minute' => 'Gameserver-Konsole: Befehle und Power-Signale pro Benutzer und Minute',
    'Read by the console proxy when it starts (restart bin/nebrix console:proxy after a change).' => 'Wird vom Konsolen-Proxy beim Start gelesen (nach einer Änderung bin/nebrix console:proxy neu starten).',

    // "Play now"
    'Play now' => 'Jetzt spielen',
    'Server address' => 'Serveradresse',
    'The address appears here as soon as the server is ready.' => 'Die Adresse erscheint hier, sobald der Server bereit ist.',
    'Reachable' => 'Erreichbar',
    'Not reachable right now' => 'Gerade nicht erreichbar',
    'Checking …' => 'Wird abgefragt …',
    'Players' => 'Spieler',
    'Version' => 'Version',
    'Ping' => 'Ping',
    'Customers see the address of their server on its page. With a status query the panel also shows players and version – it asks only the address of the server itself, at most every 30 seconds, with a timeout of 1.5 seconds.' => 'Kunden sehen die Adresse ihres Servers auf dessen Seite. Mit einer Statusabfrage zeigt das Panel zusätzlich Spielerzahl und Version – es fragt nur die Adresse des Servers selbst ab, höchstens alle 30 Sekunden und mit einem Timeout von 1,5 Sekunden.',
    'Status query' => 'Statusabfrage',
    'No status query' => 'Keine Statusabfrage',
    'Minecraft (Server List Ping)' => 'Minecraft (Server List Ping)',
    'Steam / Source (A2S_INFO)' => 'Steam / Source (A2S_INFO)',
    'Minecraft Java Edition: Server List Ping. Rust, ARK, Valheim, Counter-Strike and other Steam games: A2S_INFO over UDP.' => 'Minecraft Java Edition: Server List Ping. Rust, ARK, Valheim, Counter-Strike und andere Steam-Spiele: A2S_INFO über UDP.',
    'Query port offset' => 'Versatz des Abfrage-Ports',
    'Query port = game port + offset, e.g. 1 for Valheim, 0 for Minecraft. Games with a separate query port need their own allocation.' => 'Abfrage-Port = Spiel-Port + Versatz, z. B. 1 bei Valheim, 0 bei Minecraft. Spiele mit eigenem Abfrage-Port brauchen eine eigene Allocation.',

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
