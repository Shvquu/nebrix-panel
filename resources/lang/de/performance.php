<?php

declare(strict_types=1);

/*
 * German texts of the performance area: catalog cache, responsive images,
 * Web Vitals measurement (RUM) and the production checks.
 */
return [
    // Settings → System → Performance
    'Performance' => 'Leistung',
    'Cache the website catalog and prices for up to … seconds (0 = off)' => 'Katalog und Preise der Website bis zu … Sekunden zwischenspeichern (0 = aus)',
    'Measure the loading speed of real page views in the customer area and the administration' => 'Ladezeit echter Seitenaufrufe im Kundenbereich und in der Administration messen',
    'A small script measures LCP, CLS, INP and TTFB of a sample of page views of signed-in users and sends them without cookies or identifiers. Only daily counts per page type are stored (Admin → Performance) – no addresses, users or URLs.' => 'Ein kleines Skript misst LCP, CLS, INP und TTFB bei einer Stichprobe der Seitenaufrufe angemeldeter Benutzer und sendet sie ohne Cookies oder Kennungen. Gespeichert werden nur tägliche Anzahlen je Seitentyp (Admin → Leistung) – keine Adressen, Benutzer oder URLs.',
    'Also measure the public website and visitors who are not signed in' => 'Auch die öffentliche Website und nicht angemeldete Besucher messen',
    'Off by default. The measurement sets no cookies and stores no personal data; have your privacy policy checked before you switch it on.' => 'Standardmäßig aus. Die Messung setzt keine Cookies und speichert keine personenbezogenen Daten; lassen Sie Ihre Datenschutzerklärung prüfen, bevor Sie sie einschalten.',
    'Share of page views that are measured (percent)' => 'Anteil der gemessenen Seitenaufrufe (Prozent)',

    // Admin → Performance
    'Loading speed measured in the browsers of real visitors (75th percentile, as used by search engines) and the state of the catalog cache.' => 'In den Browsern echter Besucher gemessene Ladezeit (75. Perzentil, wie bei Suchmaschinen) und der Zustand des Katalog-Zwischenspeichers.',
    'The measurement is switched off. Switch it on under Settings → System → Performance.' => 'Die Messung ist ausgeschaltet. Schalten Sie sie unter Einstellungen → System → Leistung ein.',
    'Last :n days' => 'Letzte :n Tage',
    ':n % good' => ':n % gut',
    ':n measurements' => ':n Messungen',
    'Daily 75th percentile of the period' => 'Tägliches 75. Perzentil im Zeitraum',
    'No trend yet' => 'Noch kein Verlauf',
    'By page type' => 'Nach Seitentyp',
    'Measured share of page views: :n %' => 'Gemessener Anteil der Seitenaufrufe: :n %',
    'Page type' => 'Seitentyp',
    'Measurements' => 'Messungen',
    'No measurements in this period yet.' => 'In diesem Zeitraum gibt es noch keine Messungen.',
    'Catalog cache' => 'Katalog-Zwischenspeicher',
    'Clear cache' => 'Zwischenspeicher leeren',
    'Lifetime' => 'Lebensdauer',
    ':n seconds' => ':n Sekunden',
    'Current' => 'Aktuell',
    'Outdated – rebuilt on the next page view' => 'Veraltet – wird beim nächsten Seitenaufruf neu aufgebaut',
    'Empty' => 'Leer',
    'Prepared' => 'Aufbereitet',
    'Prices, stock, promotions, sales and games are checked on every page view; a change or the start or end of a promotion makes the next page view prepare the catalog again.' => 'Preise, Bestand, Aktionen, Sales und Spiele werden bei jedem Seitenaufruf geprüft; eine Änderung oder Beginn bzw. Ende einer Aktion lässt den nächsten Seitenaufruf den Katalog neu aufbereiten.',
    'Privacy' => 'Datenschutz',
    'Measured: the page type (for example /services/{id}) and LCP, CLS, INP or FID, and TTFB of a sample of page views. Not stored: addresses, users, cookies, URLs or single measurements – only daily counts per value range.' => 'Gemessen: der Seitentyp (zum Beispiel /services/{id}) sowie LCP, CLS, INP oder FID und TTFB einer Stichprobe der Seitenaufrufe. Nicht gespeichert: Adressen, Benutzer, Cookies, URLs oder einzelne Messwerte – nur tägliche Anzahlen je Wertebereich.',
    'Customer area and administration: :panel. Public website and visitors who are not signed in: :website.' => 'Kundenbereich und Administration: :panel. Öffentliche Website und nicht angemeldete Besucher: :website.',
    'The catalog cache has been cleared. The next page view prepares it again.' => 'Der Katalog-Zwischenspeicher wurde geleert. Der nächste Seitenaufruf baut ihn neu auf.',
    'Good' => 'Gut',
    'Needs improvement' => 'Verbesserungswürdig',
    'Poor' => 'Schlecht',
    'No data' => 'Keine Daten',
    'Largest Contentful Paint (LCP)' => 'Largest Contentful Paint (LCP)',
    'Interaction to Next Paint (INP)' => 'Interaction to Next Paint (INP)',
    'Cumulative Layout Shift (CLS)' => 'Cumulative Layout Shift (CLS)',
    'Time to First Byte (TTFB)' => 'Time to First Byte (TTFB)',
    'First Input Delay (FID)' => 'First Input Delay (FID)',
    'Products, prices, promotions and sales of the public website are prepared once and reused. Every change to products, prices, stock, promotions, sales, games or the tax settings is detected on the next page view, and the cache ends when a promotion or sale starts or ends – visitors never see an outdated price. Orders always calculate live.' => 'Produkte, Preise, Aktionen und Sales der öffentlichen Website werden einmal aufbereitet und wiederverwendet. Jede Änderung an Produkten, Preisen, Bestand, Aktionen, Sales, Spielen oder den Steuereinstellungen wird beim nächsten Seitenaufruf erkannt, und der Zwischenspeicher endet, wenn eine Aktion oder ein Sale beginnt oder endet – Besucher sehen nie einen veralteten Preis. Bestellungen rechnen immer live.',
];
