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

    // -------------------------------------------------------------- labels
    'Edit label' => 'Kennzeichnung bearbeiten',
    'Add label' => 'Kennzeichnen',
    'Nickname' => 'Spitzname',
    'Shown instead of the product name. Up to 60 characters.' => 'Wird statt des Produktnamens angezeigt. Bis zu 60 Zeichen.',
    'Color' => 'Farbe',
    'No color' => 'Keine Farbe',
    'Tags' => 'Tags',
    'Tag' => 'Tag',
    'Up to 5 tags separated by commas, e.g. "production, web".' => 'Bis zu 5 Tags, durch Kommas getrennt, z. B. „produktion, web“.',
    'Red' => 'Rot',
    'Orange' => 'Orange',
    'Yellow' => 'Gelb',
    'Green' => 'Grün',
    'Teal' => 'Türkis',
    'Blue' => 'Blau',
    'Indigo' => 'Indigo',
    'Purple' => 'Lila',
    'Pink' => 'Pink',
    'Gray' => 'Grau',
    'Show services with this tag' => 'Dienste mit diesem Tag anzeigen',
    'The label of the service has been saved.' => 'Die Kennzeichnung des Dienstes wurde gespeichert.',
    'Too many changes. Please wait a moment and try again.' => 'Zu viele Änderungen. Bitte warten Sie einen Moment und versuchen Sie es erneut.',
    'Please enter a valid nickname.' => 'Bitte geben Sie einen gültigen Spitznamen ein.',
    'Please enter valid text.' => 'Bitte geben Sie einen gültigen Text ein.',
    'The nickname may have at most 60 characters.' => 'Der Spitzname darf höchstens 60 Zeichen lang sein.',
    'Choose one of the offered colors.' => 'Bitte wählen Sie eine der angebotenen Farben.',
    'Please enter valid tags.' => 'Bitte geben Sie gültige Tags ein.',
    'A tag may have at most 24 characters.' => 'Ein Tag darf höchstens 24 Zeichen lang sein.',
    'Tags may only contain letters, digits, spaces and - _ . # +.' => 'Tags dürfen nur Buchstaben, Ziffern, Leerzeichen und - _ . # + enthalten.',
    'A service can have at most 5 tags.' => 'Ein Dienst kann höchstens 5 Tags haben.',
    'Search services' => 'Dienste durchsuchen',
    'Name, tag, address …' => 'Name, Tag, Adresse …',
    'All tags' => 'Alle Tags',
    'Reset filter' => 'Filter zurücksetzen',
    'No services match your search.' => 'Keine Dienste entsprechen Ihrer Suche.',
    ':count services shown' => ':count Dienste angezeigt',
    'Show mini graphs (CPU and memory of the last hour) on service cards' => 'Mini-Graphen (CPU und Arbeitsspeicher der letzten Stunde) auf den Dienstkarten anzeigen',
    'Servers use the cached resource graph data of Proxmox. Game servers: the panel reads the live values from Pterodactyl at most every 3 minutes per server while customers view their services.' => 'Server verwenden die zwischengespeicherten Ressourcengraphen aus Proxmox. Gameserver: Das Panel liest die Live-Werte aus Pterodactyl höchstens alle 3 Minuten je Server, während Kunden ihre Dienste ansehen.',
];
