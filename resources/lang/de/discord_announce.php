<?php

declare(strict_types=1);

/*
 * German texts of the Discord announcements and the status in Discord:
 * channel messages and command answers (customer facing, "Sie"),
 * Admin → Discord → Announcements and the settings. English source text
 * => German.
 */

return [
    // ------------------------------------------------------------ bot messages and commands
    'Current incidents' => 'Aktuelle Störungen',
    'All components are working normally.' => 'Alle Komponenten funktionieren normal.',
    'Maintenance window' => 'Wartungsfenster',
    '1 incident' => '1 Störung',
    ':n incidents' => ':n Störungen',
    'Full changelog' => 'Vollständiger Changelog',
    'Latest changes' => 'Neueste Änderungen',

    // ------------------------------------------------------------ admin
    'Announcements' => 'Ankündigungen',
    'Discord announcements' => 'Discord-Ankündigungen',
    'Posted as an embed. Discord formatting (**bold**, *italic*, links) works; nobody is pinged except the role you choose.' => 'Wird als Embed gepostet. Discord-Formatierung (**fett**, *kursiv*, Links) funktioniert; außer der gewählten Rolle wird niemand erwähnt.',
    'Enter the bot token and the server ID in the settings first.' => 'Tragen Sie zuerst den Bot-Token und die Server-ID in den Einstellungen ein.',
    'Edit announcement' => 'Ankündigung bearbeiten',
    'New announcement' => 'Neue Ankündigung',
    'Channel' => 'Kanal',
    'Channel ID' => 'Kanal-ID',
    'Only for "Other channel": right-click the channel in Discord (developer mode) → Copy channel ID.' => 'Nur für „Anderer Kanal“: Rechtsklick auf den Kanal in Discord (Entwicklermodus) → Kanal-ID kopieren.',
    'Up to 4000 characters.' => 'Bis zu 4000 Zeichen.',
    'Colour' => 'Farbe',
    'Colour (optional)' => 'Farbe (optional)',
    'Hex colour of the embed, e.g. #E74C3C. Empty: brand colour.' => 'Hex-Farbe des Embeds, z. B. #E74C3C. Leer: Markenfarbe.',
    'Role to mention' => 'Erwähnte Rolle',
    'Role to mention (role ID, optional)' => 'Erwähnte Rolle (Rollen-ID, optional)',
    'Only this role is pinged. The role must be mentionable, or the bot needs the "Mention Everyone" permission.' => 'Nur diese Rolle wird benachrichtigt. Die Rolle muss erwähnbar sein, oder der Bot braucht die Berechtigung „@everyone, @here und alle Rollen erwähnen“.',
    'Save and update in Discord' => 'Speichern und in Discord aktualisieren',
    'Post to Discord' => 'In Discord posten',
    '(pings this role)' => '(benachrichtigt diese Rolle)',
    'Discord shows the formatting of the text; the preview shows it as written.' => 'Discord zeigt die Formatierung des Textes an; die Vorschau zeigt ihn so, wie er geschrieben ist.',
    'Fill in the form and choose "Preview" to check the announcement before posting it.' => 'Füllen Sie das Formular aus und wählen Sie „Vorschau“, um die Ankündigung vor dem Posten zu prüfen.',
    'Posted announcements' => 'Gepostete Ankündigungen',
    'Posted' => 'Gepostet',
    'Delete this announcement here and in Discord?' => 'Diese Ankündigung hier und in Discord löschen?',
    'No announcements yet.' => 'Noch keine Ankündigungen.',
    'Announcements channel' => 'Ankündigungskanal',
    'Blog channel' => 'Blog-Kanal',
    'Changelog channel' => 'Changelog-Kanal',
    'Status channel' => 'Statuskanal',
    'Other channel (enter the ID)' => 'Anderer Kanal (ID eingeben)',
    'Other channel' => 'Anderer Kanal',
    'The announcement is being posted to Discord.' => 'Die Ankündigung wird in Discord gepostet.',
    'The announcement is being updated in Discord.' => 'Die Ankündigung wird in Discord aktualisiert.',
    'The announcement is being removed from Discord.' => 'Die Ankündigung wird aus Discord entfernt.',
    'Enter a valid channel ID (17 to 20 digits).' => 'Geben Sie eine gültige Kanal-ID ein (17 bis 20 Ziffern).',
    'The @everyone role cannot be mentioned.' => 'Die Rolle @everyone kann nicht erwähnt werden.',

    // ------------------------------------------------------------ settings
    'Status in Discord' => 'Status in Discord',
    'Post changelog entries to Discord' => 'Changelog-Einträge in Discord posten',
    'Posted when an entry becomes public, edited when it changes and removed when it is deleted or set back to draft.' => 'Wird gepostet, sobald ein Eintrag öffentlich wird, bei Änderungen bearbeitet und entfernt, wenn er gelöscht oder wieder zum Entwurf wird.',
    'Channel for the changelog (channel ID)' => 'Kanal für den Changelog (Kanal-ID)',
    'Role mentioned with new changelog entries (role ID, optional)' => 'Bei neuen Changelog-Einträgen erwähnte Rolle (Rollen-ID, optional)',
    'Post blog posts to Discord' => 'Blogbeiträge in Discord posten',
    'Only posts that become public from now on (or within the last 7 days) are posted; older posts are left out.' => 'Nur Beiträge, die ab jetzt (oder in den letzten 7 Tagen) öffentlich werden, werden gepostet; ältere Beiträge nicht.',
    'Channel for blog posts (channel ID)' => 'Kanal für Blogbeiträge (Kanal-ID)',
    'Role mentioned with new blog posts (role ID, optional)' => 'Bei neuen Blogbeiträgen erwähnte Rolle (Rollen-ID, optional)',
    'Default channel for announcements (channel ID)' => 'Standardkanal für Ankündigungen (Kanal-ID)',
    'Announcements are written in Admin → Discord → Announcements.' => 'Ankündigungen schreiben Sie unter Admin → Discord → Ankündigungen.',
    'Role suggested for announcements (role ID, optional)' => 'Vorgeschlagene Rolle für Ankündigungen (Rollen-ID, optional)',
    'Show the status page in Discord' => 'Statusseite in Discord anzeigen',
    'A status board message that is kept up to date, and one message per incident or maintenance with its latest update.' => 'Eine Statusübersicht, die aktuell gehalten wird, und eine Nachricht pro Störung oder Wartung mit der neuesten Meldung.',
    'Status channel (channel ID)' => 'Statuskanal (Kanal-ID)',
    'Role mentioned with new incidents (role ID, optional)' => 'Bei neuen Störungen erwähnte Rolle (Rollen-ID, optional)',
    'Show the state of the status page as bot status' => 'Zustand der Statusseite als Bot-Status anzeigen',
    'For example "Watching All systems operational". A fixed bot status text (Bot & commands) takes precedence.' => 'Zum Beispiel „Schaut Alle Systeme funktionieren“. Ein fester Bot-Statustext (Bot & Befehle) hat Vorrang.',
];
