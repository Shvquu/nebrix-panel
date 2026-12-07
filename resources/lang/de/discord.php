<?php

declare(strict_types=1);

/*
 * German texts of the Discord bot: answers of the commands (customer facing,
 * "Sie"), Admin → Discord and the settings. English source text => German.
 */

return [
    // ------------------------------------------------------------ bot answers
    'This bot only works on our Discord server.' => 'Dieser Bot funktioniert nur auf unserem Discord-Server.',
    'This action is not available.' => 'Diese Aktion ist nicht verfügbar.',
    'This command is not available.' => 'Dieser Befehl ist nicht verfügbar.',
    'Something went wrong. Please try again later.' => 'Etwas ist schiefgelaufen. Bitte versuchen Sie es später erneut.',
    'Your Discord account is not linked with a customer account yet. Link it in the customer area under Account → Communication: :url' => 'Ihr Discord-Konto ist noch nicht mit einem Kundenkonto verknüpft. Verknüpfen Sie es im Kundenbereich unter Konto → Kommunikation: :url',
    'Your Discord account is linked with your customer account. You can remove the link in the customer area.' => 'Ihr Discord-Konto ist mit Ihrem Kundenkonto verknüpft. Die Verknüpfung können Sie im Kundenbereich aufheben.',
    'Sign in to the customer area and link your Discord account under Account → Communication.' => 'Melden Sie sich im Kundenbereich an und verknüpfen Sie Ihr Discord-Konto unter Konto → Kommunikation.',
    'Open the customer area' => 'Kundenbereich öffnen',
    'Your customer account' => 'Ihr Kundenkonto',
    ':n suspended' => ':n gesperrt',
    'Your services' => 'Ihre Dienste',
    'You have no services yet.' => 'Sie haben noch keine Dienste.',
    'due' => 'fällig',
    'overdue since' => 'überfällig seit',
    'More services in the customer area.' => 'Weitere Dienste im Kundenbereich.',
    'More invoices in the customer area.' => 'Weitere Rechnungen im Kundenbereich.',
    'All services' => 'Alle Dienste',
    'Pay invoices' => 'Rechnungen bezahlen',
    'Commands of the :brand bot' => 'Befehle des :brand-Bots',

    // ------------------------------------------------------------ admin
    'Discord' => 'Discord',
    'Discord bot' => 'Discord-Bot',
    'Slash commands, announcements, tickets, giveaways, role panels and the status of the panel on your Discord server.' => 'Slash-Befehle, Ankündigungen, Tickets, Gewinnspiele, Rollen-Panels und der Status des Panels auf Ihrem Discord-Server.',
    'Setup' => 'Einrichtung',
    'To do' => 'Offen',
    'Application ID' => 'Anwendungs-ID',
    'Bot token' => 'Bot-Token',
    'Server ID' => 'Server-ID',
    'Application public key' => 'Öffentlicher Schlüssel der Anwendung',
    'Slash commands and buttons switched on' => 'Slash-Befehle und Schaltflächen eingeschaltet',
    'Gateway switched on' => 'Gateway eingeschaltet',
    'Interactions endpoint URL (developer portal → General information):' => 'Interactions-Endpoint-URL (Entwicklerportal → General Information):',
    'Add the bot to the server' => 'Bot zum Server hinzufügen',
    'Gateway connection' => 'Gateway-Verbindung',
    'Connecting' => 'Verbindet',
    'Switched off' => 'Ausgeschaltet',
    'Stopped' => 'Angehalten',
    'Never started' => 'Nie gestartet',
    'Bot user:' => 'Bot-Benutzer:',
    'Last heartbeat:' => 'Letzter Heartbeat:',
    'Runs as the "discord" service of docker-compose (bin/nebrix discord:gateway). Needed for reaction roles, messages in ticket threads and the bot status.' => 'Läuft als Dienst „discord“ in docker-compose (bin/nebrix discord:gateway). Nötig für Reaktionsrollen, Nachrichten in Ticket-Threads und den Bot-Status.',
    'Slash commands' => 'Slash-Befehle',
    'Register commands' => 'Befehle registrieren',
    'Last registration:' => 'Letzte Registrierung:',
    'The commands have not been registered on the server yet.' => 'Die Befehle wurden noch nicht auf dem Server registriert.',
    'German name' => 'Deutscher Name',
    'No command is switched on.' => 'Kein Befehl ist eingeschaltet.',
    'Messages of the bot' => 'Nachrichten des Bots',
    'Kind' => 'Art',
    'Messages' => 'Nachrichten',
    'Last change' => 'Letzte Änderung',
    'The bot has not posted anything yet.' => 'Der Bot hat noch nichts gepostet.',
    'Failed deliveries' => 'Fehlgeschlagene Zustellungen',
    'deleting' => 'wird gelöscht',
    'deleted' => 'gelöscht',
    'Commands registered on the Discord server.' => 'Befehle auf dem Discord-Server registriert.',
    'Discord refused the registration: ' => 'Discord hat die Registrierung abgelehnt: ',
    'Configure the Discord bot, post announcements, run giveaways and role panels' => 'Discord-Bot einrichten, Ankündigungen posten, Gewinnspiele und Rollen-Panels verwalten',

    // ------------------------------------------------------------ settings
    'Account link & roles' => 'Kontoverknüpfung & Rollen',
    'Bot & commands' => 'Bot & Befehle',
    'Answer slash commands, buttons and forms' => 'Slash-Befehle, Schaltflächen und Formulare beantworten',
    'Enter the interactions endpoint URL shown in Admin → Discord in the developer portal, then register the commands there.' => 'Tragen Sie die unter Admin → Discord angezeigte Interactions-Endpoint-URL im Entwicklerportal ein und registrieren Sie dort anschließend die Befehle.',
    'Developer portal → General information → Public key. Every request to the interactions endpoint is checked with it.' => 'Entwicklerportal → General Information → Public Key. Jede Anfrage an den Interactions-Endpoint wird damit geprüft.',
    'Run the gateway connection (reaction roles, ticket messages, bot status)' => 'Gateway-Verbindung betreiben (Reaktionsrollen, Ticket-Nachrichten, Bot-Status)',
    'Needs the "discord" service of docker-compose (bin/nebrix discord:gateway).' => 'Benötigt den Dienst „discord“ aus docker-compose (bin/nebrix discord:gateway).',
    'Read message texts in ticket threads (privileged "Message Content" intent)' => 'Nachrichtentexte in Ticket-Threads lesen (privilegierter „Message Content“-Intent)',
    'Switch on "Message Content Intent" in the developer portal first; otherwise Discord closes the connection. Without it, customers answer tickets with the "Reply" button.' => 'Schalten Sie zuerst „Message Content Intent“ im Entwicklerportal ein, sonst beendet Discord die Verbindung. Ohne ihn antworten Kunden über die Schaltfläche „Antworten“.',
    'Bot status text' => 'Status-Text des Bots',
    'Shown as "Watching …". Empty: the bot shows the state of the status page.' => 'Wird als „Schaut …“ angezeigt. Leer: Der Bot zeigt den Zustand der Statusseite.',

    // ------------------------------------------------------------ security review
    'linked customer' => 'verknüpfter Kunde',
    'unlinked' => 'nicht mehr verknüpft',
    'The role :role is used by the panel itself (support role of the tickets or a role of the account link) and cannot be picked by members.' => 'Die Rolle :role verwendet das Panel selbst (Support-Rolle der Tickets oder eine Rolle der Kontoverknüpfung) und kann nicht von Mitgliedern gewählt werden.',
];
