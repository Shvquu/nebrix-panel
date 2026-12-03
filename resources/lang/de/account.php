<?php

declare(strict_types=1);

/*
 * German texts of the account area (redesign phase 5.8): shared confirmation
 * dialog, account sub-navigation, settings page, profile, security, team,
 * notification preferences, SSH keys, API tokens, referral and partner pages.
 */
return [
    // Confirmation dialog (partials/ui/confirm.twig)
    'Please confirm' => 'Bitte bestätigen',
    'Confirm' => 'Bestätigen',

    // Settings page
    'Language, appearance and how renewals are paid. Your personal data is on the profile page, e-mail address and password on the security page.' => 'Sprache, Darstellung und wie Verlängerungen bezahlt werden. Ihre persönlichen Daten finden Sie auf der Profilseite, E-Mail-Adresse und Passwort auf der Sicherheitsseite.',
    'Preferences' => 'Grundeinstellungen',
    'Used for the customer area and the e-mails we send you.' => 'Gilt für den Kundenbereich und die E-Mails, die wir Ihnen senden.',
    'Appearance' => 'Darstellung',
    'Bright surfaces, dark text.' => 'Helle Flächen, dunkle Schrift.',
    'The dark palette of the panel.' => 'Die dunkle Farbpalette des Panels.',
    'Switches with your operating system.' => 'Wechselt mit Ihrem Betriebssystem.',
    'Stored in this browser only; the menu in the top bar changes it as well.' => 'Wird nur in diesem Browser gespeichert; das Menü in der oberen Leiste ändert sie ebenfalls.',
    'Automatic payment from credit is currently switched off for all customers; your choice is kept for when it is enabled.' => 'Die automatische Zahlung aus dem Guthaben ist derzeit für alle Kunden abgeschaltet; Ihre Wahl bleibt gespeichert, bis sie wieder aktiviert wird.',
    'Save settings' => 'Einstellungen speichern',
    'Your settings have been saved.' => 'Ihre Einstellungen wurden gespeichert.',
    'The order and visibility of the dashboard widgets are stored for your account.' => 'Reihenfolge und Sichtbarkeit der Dashboard-Widgets werden für Ihr Konto gespeichert.',
    'Notifications & e-mails' => 'Benachrichtigungen & E-Mails',
    'Which events you are told about by e-mail or Discord.' => 'Über welche Ereignisse Sie per E-Mail oder Discord informiert werden.',
    'Optional e-mails such as the newsletter and review invitations.' => 'Optionale E-Mails wie der Newsletter und Bewertungseinladungen.',
    'Notification center' => 'Benachrichtigungszentrale',
    'Everything that happened with your invoices, services and tickets.' => 'Alles, was bei Ihren Rechnungen, Diensten und Tickets passiert ist.',
    'Personal data & security' => 'Persönliche Daten & Sicherheit',
    'Name, company, address and phone number for your invoices.' => 'Name, Firma, Adresse und Telefonnummer für Ihre Rechnungen.',
    'Password, two-factor authentication and sessions.' => 'Passwort, Zwei-Faktor-Authentifizierung und Sitzungen.',

    // Profile
    'Personal data' => 'Persönliche Daten',
    'Billing address' => 'Rechnungsadresse',
    'The country determines the VAT on your invoices.' => 'Das Land bestimmt die Umsatzsteuer auf Ihren Rechnungen.',
    'Business customers' => 'Geschäftskunden',
    'Business customers receive e-invoices; they need the full address and the company name.' => 'Geschäftskunden erhalten E-Rechnungen; dafür sind die vollständige Adresse und der Firmenname erforderlich.',
    'Your account' => 'Ihr Konto',
    'Customer number' => 'Kundennummer',
    'Customer since' => 'Kunde seit',
    'Looking for a setting?' => 'Suchen Sie eine Einstellung?',
    'Language, appearance and automatic payment from credit.' => 'Sprache, Darstellung und automatische Zahlung aus dem Guthaben.',

    // Security
    'Automated client' => 'Automatisierter Client',
    ':browser on :os' => ':browser unter :os',
    'Unknown device' => 'Unbekanntes Gerät',
    'Changing the password signs out every other session.' => 'Mit dem Passwortwechsel werden alle anderen Sitzungen abgemeldet.',
    'Disable' => 'Deaktivieren',
    'Install an authenticator app on your phone.' => 'Installieren Sie eine Authenticator-App auf Ihrem Telefon.',
    'Scan the QR code we show you and confirm with the 6-digit code.' => 'Scannen Sie den angezeigten QR-Code und bestätigen Sie mit dem 6-stelligen Code.',
    'Store the recovery codes in a safe place.' => 'Bewahren Sie die Wiederherstellungscodes an einem sicheren Ort auf.',
    ':n sessions' => ':n Sitzungen',

    // Team, e-mail settings, newsletter & reviews
    'Team members' => 'Teammitglieder',
    'Actions' => 'Aktionen',
    'More e-mail settings' => 'Weitere E-Mail-Einstellungen',
    'Optional e-mails' => 'Optionale E-Mails',
    'Receive the newsletter' => 'Newsletter erhalten',
    'Receive review invitations' => 'Bewertungseinladungen erhalten',

    // SSH keys, API tokens, referral & partner program, team invitation
    'You have reached the maximum of :max keys. Delete a key to add another one.' => 'Sie haben das Maximum von :max Schlüsseln erreicht. Löschen Sie einen Schlüssel, um einen weiteren hinzuzufügen.',
    'Personal access tokens for the REST API. Send a token as "Authorization: Bearer …".' => 'Persönliche Zugriffstoken für die REST-API. Senden Sie ein Token als „Authorization: Bearer …“.',
    'Create a token to use the REST API from your own scripts and applications.' => 'Erstellen Sie ein Token, um die REST-API aus eigenen Skripten und Anwendungen zu nutzen.',
    'Share your personal link – every friend who becomes a paying customer earns you credit.' => 'Teilen Sie Ihren persönlichen Link – jeder Freund, der zahlender Kunde wird, bringt Ihnen Guthaben.',
    'Store your payout details first.' => 'Hinterlegen Sie zuerst Ihre Auszahlungsdaten.',
    'Available from :amount payable commissions.' => 'Verfügbar ab :amount auszahlbarer Provisionen.',
    'stored' => 'hinterlegt',
    'Commissions appear here as soon as a referred customer pays an invoice.' => 'Provisionen erscheinen hier, sobald ein geworbener Kunde eine Rechnung bezahlt.',
    'Request a payout once your payable commissions reach the minimum.' => 'Fordern Sie eine Auszahlung an, sobald Ihre auszahlbaren Provisionen das Minimum erreichen.',
    'You can leave the account again at any time on your team page.' => 'Sie können das Konto jederzeit auf Ihrer Team-Seite wieder verlassen.',
    'Not now' => 'Jetzt nicht',

    // Notification center, public pages
    ':n new' => ':n neu',
    'Back to the panel' => 'Zurück zum Panel',
];
