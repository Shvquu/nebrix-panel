# Nebrix-Theme für Pterodactyl 2.0

Ein natives Theme für das Theme-System von Pterodactyl 2.0, im Design von nebrix.net und dem
Nebrix-Kundenbereich: dunkle Sidebar, Nebrix-Farben (`#7545f5`, `#20c8e8`, `#0d1221`), Inter, gerundete
Karten und Buttons wie in `public/assets/css/ui.css`.

Support, Rechnungen, Bestellungen und das Kundenkonto bleiben im Nebrix-Kundenbereich. Das Theme baut
dafür nichts nach, sondern verlinkt dorthin:

| Wo | Link |
| --- | --- |
| Sidebar, Gruppe „Nebrix-Kundenbereich“ | Kundenbereich, Meine Services, Rechnungen, Support-Tickets, Systemstatus |
| Sidebar auf einer Server-Seite | „Support anfragen“ öffnet `/tickets/create` mit Betreff und Nachricht zum Server vorausgefüllt |
| Kopfzeile | „Support“ und „Gameserver bestellen“ (`/store?group=gameserver`, abschaltbar) |
| Über der Serverliste | Hinweis „Verträge, Rechnungen und Support“ mit Support, Rechnungen, Bestellen |
| Konto-Seite | Hinweis, dass dort nur der Panel-Zugang geändert wird, mit Link zum Kundenkonto |
| Anmeldeseite | Nebrix-Anmeldung im geteilten Layout, „Support kontaktieren“, Kundenbereich |

![Dashboard](docs/dashboard.png)

Weitere Ansichten: [Server-Konsole](docs/server.png), [Anmeldung](docs/login.png),
[helles Design](docs/dashboard-light.png), [Smartphone](docs/dashboard-mobile.png). Die Bilder sind aus
den Beispieldaten (Fixtures) des Pterodactyl-SDK gerendert, nicht aus einem laufenden Panel.

## Was das Theme ändert

* `src/theme.css`: alle Farb-, Form- und Schrift-Tokens für das dunkle (Standard) und helle Design,
  Konsole und Datei-Editor in Nebrix-Farben, Inter als mitgelieferte Schrift (kein externer Font-Server).
* `src/views/Shell.tsx` (`layout.app`): Sidebar wie im Nebrix-Panel mit den Gruppen Gameserver, dem
  Bereich (Server, Konto oder Administration) und Nebrix-Kundenbereich; darunter Nutzer, Hell/Dunkel,
  Abmelden. Unter 1024 px wird die Sidebar zur Schublade.
* `layout.server`, `layout.account`, `layout.admin`: schlank, weil die Sidebar deren Navigation zeichnet.
  Alle Slots bleiben erhalten, Erweiterungen erscheinen also weiter.
* `src/views/AuthLayout.tsx`, `src/views/LoginPage.tsx`: Anmeldung im Stil von `auth.css`. Das Formular
  läuft komplett über die Engine (CSRF, Captcha, Zwei-Faktor, Weiterleitung).
* `src/skins.ts`: Buttons, Karten und Badges wie `.ui-btn`, `.ui-card`.
* Alles andere (Konsole, Dateien, Backups, Admin-Seiten) bleibt die Pterodactyl-Oberfläche, nur in
  Nebrix-Farben.

## Einstellungen (Admin › Themes › Nebrix)

| Einstellung | Standard | Wirkung |
| --- | --- | --- |
| Adresse des Nebrix-Kundenbereichs | `https://nebrix.net` | Basis aller Links. Nur `http(s)://` wird angenommen. |
| Logo | leer | Logo in Sidebar und Anmeldung; ohne Logo erscheinen Initiale und Panel-Name. |
| Markenfarbe / Akzentfarbe | `#7545f5` / `#20c8e8` | Wie `branding.primary_color` / `accent_color` im Nebrix-Panel. |
| Button „Gameserver bestellen“ | an | Blendet die Bestell-Links aus. |

Den Panel-Namen (z. B. „Nebrix Games“) stellst du wie bisher unter Admin › Einstellungen ein.

## Installation

Voraussetzung: Pterodactyl **2.0.x** (das Theme verlangt `panel ^2.0.0`, `sdk >=2.0.0 <3.0`). Alle
Befehle im Panel-Verzeichnis, meist `/var/www/pterodactyl`, als der Nutzer, dem das Panel gehört.

### A: Fertiges Paket (kein Node auf dem Server nötig)

```sh
# 1. Paket auf den Server kopieren, z. B. nach /tmp
scp pterodactyl-theme/release/nebrix-1.0.0.pteroext root@DEIN-SERVER:/tmp/

# 2. installieren und aktivieren (als Erweiterung)
cd /var/www/pterodactyl
php artisan p:extension:install /tmp/nebrix-1.0.0.pteroext --enable
```

3. Erst ansehen: Admin › Themes › Nebrix › **Preview for me**. Nur du siehst dann das Theme.
4. Unter Admin › Themes › Nebrix die Adresse des Kundenbereichs und das Logo eintragen.
5. Für alle freischalten: `php artisan p:theme:activate nebrix` (oder „Activate“ auf Admin › Themes).

### B: Aus dem Quellcode bauen

```sh
cp -r pterodactyl-theme /var/www/pterodactyl/extensions/nebrix
cd /var/www/pterodactyl/extensions/nebrix
npm install            # nutzt das SDK des Panels unter ../../packages/sdk
npm run typecheck && npm test && npm run build
npm run doctor         # prüft Manifest und Build gegen das Panel
php ../../artisan p:extension:dev . --enable
php ../../artisan p:theme:activate nebrix
```

`npm run pack` erzeugt danach ein neues `.pteroext` für andere Panels.

## Updates von Pterodactyl

Das Theme ändert keine Panel-Dateien. Es liegt als Erweiterung im `extensions`-Verzeichnis, ein
Panel-Update überschreibt es also nicht.

* Innerhalb von 2.x bleibt die Theme-Schnittstelle stabil; normalerweise ist nach einem Update nichts zu tun.
* Passt die Version nicht mehr, markiert das Panel das Theme auf der Erweiterungsseite als fehlerhaft
  und zeigt bis zum Update automatisch das Standard-Theme. Dann Variante B mit dem neuen SDK bauen
  (`npm run typecheck` zeigt, was sich geändert hat).
* Notfall: `?safe_mode=1` an eine Panel-URL hängen zeigt das Panel ohne Theme, `php artisan p:theme:reset`
  schaltet zurück auf das Standard-Theme.

## Entwicklung

```sh
npm run dev     # baut bei jeder Änderung neu
npm test        # 12 Tests: Links, Sidebar mit Slots, Anmeldung, Hinweise, Buttons, Stylesheet
```

Neue Links in den Kundenbereich gehören in `NEBRIX_PAGES` in `src/nebrix.ts`, damit Pfade an einer
Stelle stehen. Ändert sich ein Pfad im Nebrix-Panel (`src/Shell/CustomerNavigation.php`,
`config/routes/*.php`), hier mitziehen.
