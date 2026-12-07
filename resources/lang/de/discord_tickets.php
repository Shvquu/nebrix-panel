<?php

declare(strict_types=1);

/*
 * German texts of the support tickets in Discord: answers of the bot and
 * messages in ticket threads (customer facing, "Sie"), Admin → Discord →
 * Tickets and the settings. English source text => German.
 */

return [
    // ------------------------------------------------------------ bot answers
    'Open a ticket' => 'Ticket erstellen',
    'How can we help?' => 'Wie können wir helfen?',
    'Describe your request. Never send passwords.' => 'Beschreiben Sie Ihr Anliegen. Senden Sie niemals Passwörter.',
    'Please enter a subject (3 to 120 characters) and a message (10 to 2000 characters).' => 'Bitte geben Sie einen Betreff (3 bis 120 Zeichen) und eine Nachricht (10 bis 2000 Zeichen) ein.',
    'Tickets in Discord are not set up yet. Please open your ticket in the customer area: :url' => 'Tickets über Discord sind noch nicht eingerichtet. Bitte erstellen Sie Ihr Ticket im Kundenbereich: :url',
    'You have opened several tickets in a short time. Please wait before opening another one.' => 'Sie haben in kurzer Zeit mehrere Tickets erstellt. Bitte warten Sie, bevor Sie ein weiteres Ticket erstellen.',
    'Ticket #:id has been created. Your private thread is being opened …' => 'Ticket #:id wurde erstellt. Ihr privater Thread wird geöffnet …',
    'Only the customer of this ticket and the support team can answer here.' => 'Nur der Kunde dieses Tickets und das Support-Team können hier antworten.',
    'Reply to ticket #:id' => 'Antwort auf Ticket #:id',
    'Your reply' => 'Ihre Antwort',
    'Please enter a reply of 2 to 2000 characters.' => 'Bitte geben Sie eine Antwort mit 2 bis 2000 Zeichen ein.',
    'You have sent many replies in a short time. Please wait a moment.' => 'Sie haben in kurzer Zeit viele Antworten gesendet. Bitte warten Sie einen Moment.',
    'Your reply has been added to ticket #:id.' => 'Ihre Antwort wurde zu Ticket #:id hinzugefügt.',
    'Only the customer of this ticket and the support team can close it.' => 'Nur der Kunde dieses Tickets und das Support-Team können es schließen.',
    'This ticket is already closed.' => 'Dieses Ticket ist bereits geschlossen.',
    'Close ticket #:id? You can reopen it later by replying in the customer area.' => 'Ticket #:id schließen? Sie können es später mit einer Antwort im Kundenbereich wieder öffnen.',
    'Close ticket' => 'Ticket schließen',
    'Ticket #:id has been closed.' => 'Ticket #:id wurde geschlossen.',
    'Open in the customer area' => 'Im Kundenbereich öffnen',
    'Your ticket #:id is open. Continue in your private thread: :thread' => 'Ihr Ticket #:id ist eröffnet. Weiter geht es in Ihrem privaten Thread: :thread',
    'Your ticket #:id was created, but the private thread could not be opened. Please continue in the customer area: :url' => 'Ihr Ticket #:id wurde erstellt, der private Thread konnte aber nicht geöffnet werden. Bitte fahren Sie im Kundenbereich fort: :url',

    // ------------------------------------------------------------ ticket panel and threads
    ':brand support' => ':brand Support',
    'Do you need help with one of your services or your invoices? Open a ticket: our team answers in a private thread that only you and the support team can see. You can follow the ticket in the customer area as well.' => 'Brauchen Sie Hilfe zu einem Ihrer Dienste oder Ihren Rechnungen? Erstellen Sie ein Ticket: Unser Team antwortet in einem privaten Thread, den nur Sie und das Support-Team sehen. Das Ticket finden Sie auch im Kundenbereich.',
    'Your Discord account must be linked with your customer account (Account → Communication).' => 'Dazu muss Ihr Discord-Konto mit Ihrem Kundenkonto verknüpft sein (Konto → Kommunikation).',
    'Ticket #:id' => 'Ticket #:id',
    'This ticket is closed.' => 'Dieses Ticket ist geschlossen.',
    'Answer with the Reply button. The support team also answers in the customer area; answers appear here.' => 'Antworten Sie mit der Schaltfläche „Antworten“. Antworten des Support-Teams aus dem Kundenbereich erscheinen hier.',
    'Read the full message in the customer area' => 'Ganze Nachricht im Kundenbereich lesen',
    'This ticket has been reopened.' => 'Dieses Ticket wurde wieder geöffnet.',
    'This ticket has been closed. If you need more help, reply in the customer area to reopen it or open a new ticket.' => 'Dieses Ticket wurde geschlossen. Wenn Sie weitere Hilfe brauchen, antworten Sie im Kundenbereich, um es wieder zu öffnen, oder erstellen Sie ein neues Ticket.',
    'This ticket is closed, so your message was not added. Reply in the customer area to reopen it or open a new ticket.' => 'Dieses Ticket ist geschlossen, Ihre Nachricht wurde daher nicht übernommen. Antworten Sie im Kundenbereich, um es wieder zu öffnen, oder erstellen Sie ein neues Ticket.',
    'This message is too long for the ticket (at most :max characters) and was not added. Please split it or answer in the customer area.' => 'Diese Nachricht ist für das Ticket zu lang (höchstens :max Zeichen) und wurde nicht übernommen. Bitte teilen Sie sie auf oder antworten Sie im Kundenbereich.',
    'You have sent many replies in a short time. This message was not added to the ticket. Please wait a moment.' => 'Sie haben in kurzer Zeit viele Antworten gesendet. Diese Nachricht wurde nicht zum Ticket hinzugefügt. Bitte warten Sie einen Moment.',
    'Attachments (Discord links, valid for a limited time):' => 'Anhänge (Discord-Links, nur begrenzt gültig):',
    'Ticket #:id opened in Discord: :subject' => 'Ticket #:id in Discord eröffnet: :subject',
    'Ticket #:id closed: :subject' => 'Ticket #:id geschlossen: :subject',
    'via Discord' => 'über Discord',
    'via the customer area' => 'über den Kundenbereich',

    // ------------------------------------------------------------ Admin → Discord → Tickets
    'Tickets in Discord' => 'Tickets in Discord',
    'Customers open and answer support tickets in private Discord threads. The tickets stay in the panel; answers from the admin area appear in the thread.' => 'Kunden erstellen und beantworten Support-Tickets in privaten Discord-Threads. Die Tickets bleiben im Panel; Antworten aus dem Adminbereich erscheinen im Thread.',
    'Ticket panel' => 'Ticket-Panel',
    'Tickets in Discord switched on' => 'Tickets in Discord eingeschaltet',
    'Support tickets switched on in the panel' => 'Support-Tickets im Panel eingeschaltet',
    'Bot token and server ID' => 'Bot-Token und Server-ID',
    'Channel of the ticket panel' => 'Kanal des Ticket-Panels',
    'Threads are created in channel' => 'Threads werden erstellt in Kanal',
    'support role' => 'Support-Rolle',
    'log channel' => 'Log-Kanal',
    'Messages written in ticket threads are added to the ticket (message content is switched on).' => 'Nachrichten in Ticket-Threads werden zum Ticket hinzugefügt (Nachrichteninhalt ist eingeschaltet).',
    'Customers answer with the Reply button; messages written in the thread are not read (message content is switched off).' => 'Kunden antworten mit der Schaltfläche „Antworten“; im Thread geschriebene Nachrichten werden nicht gelesen (Nachrichteninhalt ist ausgeschaltet).',
    'The ticket panel has not been posted yet.' => 'Das Ticket-Panel wurde noch nicht gepostet.',
    'Update the panel' => 'Panel aktualisieren',
    'Post the panel' => 'Panel posten',
    'Remove the ticket panel from Discord? Existing ticket threads stay.' => 'Das Ticket-Panel aus Discord entfernen? Bestehende Ticket-Threads bleiben erhalten.',
    'Remove the panel' => 'Panel entfernen',
    'Tickets from Discord' => 'Tickets aus Discord',
    ':n without a thread' => ':n ohne Thread',
    ':n open tickets' => ':n offene Tickets',
    ':n in total' => ':n insgesamt',
    'Being created' => 'Wird erstellt',
    'Thread' => 'Thread',
    'No ticket has been opened in Discord yet.' => 'In Discord wurde noch kein Ticket erstellt.',
    'Threads that could not be created' => 'Threads, die nicht erstellt werden konnten',
    'Switch on tickets in Discord and set the channel of the ticket panel first.' => 'Schalten Sie zuerst Tickets in Discord ein und legen Sie den Kanal des Ticket-Panels fest.',
    'The ticket panel is being posted to Discord.' => 'Das Ticket-Panel wird in Discord gepostet.',
    'The ticket panel is being removed from Discord.' => 'Das Ticket-Panel wird aus Discord entfernt.',

    // ------------------------------------------------------------ settings
    'Customers can open and answer tickets in Discord' => 'Kunden können Tickets in Discord erstellen und beantworten',
    'Needs support tickets switched on (Settings → System) and the panel posted in Admin → Discord → Tickets. Tickets stay in the panel; Discord only shows them in a private thread.' => 'Erfordert eingeschaltete Support-Tickets (Einstellungen → System) und das in Admin → Discord → Tickets gepostete Panel. Die Tickets bleiben im Panel; Discord zeigt sie nur in einem privaten Thread.',
    'Channel of the ticket panel (channel ID)' => 'Kanal des Ticket-Panels (Kanal-ID)',
    'The bot posts a message with the "Open a ticket" button here.' => 'Der Bot postet hier eine Nachricht mit der Schaltfläche „Ticket erstellen“.',
    'Text channel for the private ticket threads (channel ID)' => 'Textkanal für die privaten Ticket-Threads (Kanal-ID)',
    'Empty: the channel of the panel. The bot needs "Create Private Threads", "Send Messages in Threads" and "Manage Threads" there.' => 'Leer: der Kanal des Panels. Der Bot braucht dort „Private Threads erstellen“, „Nachrichten in Threads senden“ und „Threads verwalten“.',
    'Support role to add to new threads (role ID, optional)' => 'Support-Rolle, die neuen Threads hinzugefügt wird (Rollen-ID, optional)',
    'Mentioned once in the first message of a thread, which adds the members of the role who can see the channel. The role grants no rights in the panel.' => 'Wird einmal in der ersten Nachricht eines Threads erwähnt; dadurch kommen die Mitglieder der Rolle hinzu, die den Kanal sehen. Die Rolle gibt keine Rechte im Panel.',
    'Log channel for opened and closed tickets (channel ID, optional)' => 'Log-Kanal für eröffnete und geschlossene Tickets (Kanal-ID, optional)',
    'Only the ticket number, the subject and a link to the admin area are posted – no message texts. Use a channel only staff can see.' => 'Gepostet werden nur Ticketnummer, Betreff und ein Link in den Adminbereich – keine Nachrichtentexte. Verwenden Sie einen Kanal, den nur Mitarbeiter sehen.',
];
