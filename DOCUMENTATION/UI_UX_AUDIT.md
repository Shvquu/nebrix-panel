# UI/UX audit of the customer panel (redesign phase 1)

Status: analysis only, no code was changed. Basis: commit `bcb89e0` of `claude/determined-darwin-pin7xv`,
screenshots taken on 2026-12-02 with a demo database (`nebrix_t_test_auditdemo`, seeded with the catalog demo
plus a VPS, a domain, a webhosting package, a suspended server, two tickets, invoices, transactions, credit,
a planned maintenance, in-app notifications and a shared service). Screenshots are in `.screenshots/audit/`
of the worktree (not committed) and are referred to by file name below; `desk-*` = 1440 px, `mob-*` = 390 px,
`*-dark` = dark theme. The demo branding uses the seeded primary colour `#e11d48`, so every accent in the
screenshots is red/pink; the shipped default is `#6d28d9`.

Companion documents: `REDESIGN_PLAN.md` (phases 2–8) and `COMPONENT_ARCHITECTURE.md` (target components).

## 1. Project structure and stack

| Layer | Where | Notes |
|---|---|---|
| Runtime | PHP 8.3/8.4, custom framework in `src/` (PSR-4 `Nebrix\`), MariaDB | No full-stack framework; HTTP kernel, router, container in `src/Http`, `src/Core` (`DOCUMENTATION/ARCHITECTURE.md`). |
| Routes | `config/routes.php` (core customer/admin/API routes) + `config/routes/<area>.php` (loaded by `glob`) | Middleware aliases `auth`, `guest`, `verified`, `staff`, `permission:<perm>`. Every POST is CSRF-protected by the global `VerifyCsrfToken`. |
| Controllers | `src/Controller/Customer/*`, `src/Controller/Account/*`, `src/Controller/Shell/*` (search, notifications, transactions), `src/Controller/StatusController.php`, `src/Controller/Support/*` | Extend `Nebrix\Http\Controller`: `render()`, `flash()`, `redirect()`, `user()`, `audit()`. |
| Templates | Twig in `resources/views` with global auto-escaping (`src/View/View.php`) | Layouts in `resources/views/layouts/` (`base`, `customer`, `admin`, `auth`, `status`, `website`); macros in `resources/views/macros/` (`icons`, `forms`, `empty`); partials in `resources/views/partials/` (+ `partials/shell/`). |
| Twig helpers | `src/View/TwigExtension.php`, `src/Shell/ShellTwigExtension.php`, `src/View/PerformanceExtension.php` | Functions: `csrf_field`, `csrf_token`, `can`, `old`, `error`, `asset` (adds `?v=<mtime hash>`), `setting`, `t`, `active(prefix, exact)`, `query`, `app_query`, `portal_groups`, `notifications_unread`, `picture`, `preload_fonts`, `rum`. Filters: `t`, `plural`, `money`, `percent`, `dt`, `d`, `status_class`, `humanize`, `bytes`. Globals: `theme`, `auth_user`, `current_path`, `flashes`, `errors`, `brand`, `locale`. |
| Assets | `public/assets/css/*.css`, `public/assets/js/*.js`, `public/assets/js/shell/*`, `public/assets/js/dashboard/*`, `public/assets/vendor/novnc` | Vanilla CSS/JS, no build step, no bundler, no npm dependency. `public/assets/fonts/` does not exist (no web fonts shipped, see `DOCUMENTATION/PERFORMANCE.md`). |
| CSP | `src/Http/SecurityHeaders.php` | `default-src 'self'; script-src 'self' 'inline-speculation-rules'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; base-uri 'self'; form-action 'self' + Stripe/PayPal; frame-ancestors 'none'`. **No inline `<script>`, `<style>`, `style=""` or `on*=` attributes anywhere.** Data for JS goes into `data-*` attributes (JSON allowed). Brand colours are served by `/branding.css` (`src/Controller/BrandingController.php`). |
| Translations | `resources/lang/de.php` (1 890 keys, shared, frozen for feature teams) + `resources/lang/de/<area>.php` (13 files, e.g. `shell.php` 89 keys, `dashboard.php` 159 keys) | English text is the key; templates use `'Text'|t`. `tests/Unit/View/TranslationCoverageTest.php` scans templates for `'…'|t`, `f.<macro>(…, 'Label')`, `help: '…'`, inline select options, `flash($request, 'type', '…')` in controllers, settings labels/help/options, permissions, product fields and mail templates – **every new UI string needs a German entry** (`resources/lang/de/<area>.php`, customers addressed with "Sie"). |
| Tests | `tests/Feature/*` (full HTTP requests, `tests/FeatureTestCase.php`), `tests/Feature/Shell/*` (palette, toasts, bell, bottom nav, motion, empty states), `tests/Feature/Dashboard/*`, `tests/Feature/Performance/QueryCountTest.php`, `tests/Unit/View/*` | PHPUnit on PHP 8.3 and 8.4 (`nxtest.sh` / `nxtest84.sh`), PHPStan (`phpstan.neon.dist`). Playwright (`/opt/node-tools/node_modules/playwright`) is available on the build machine only for screenshots; it is not a project dependency. |

## 2. Existing design system

### 2.1 Stylesheets

| File | Size | Loaded by | Content |
|---|---|---|---|
| `app.css` | 39.0 KB | every layout (`layouts/base.twig`) | tokens, reset, app shell (`.app`, `.sidebar`, `.topbar`, `.content`), cards, grid, stats, `dl.details`, tables, forms, buttons, badges, alerts, tabs, pagination, auth pages, misc utilities, **customer portal** (`.portal`, `.p-*`), **status page** (`.st-*`), **admin portal** (`.a-hero`, `.a-stats`, `.p-nav-compact`), range sliders of the configurator |
| `shell.css` | 20.2 KB | every layout | `kbd`, command palette (`.cp*`), `.nx-highlight`, skeletons (`.nx-skeleton*`), toasts (`.nx-toast*`), view transitions, notification bell + list (`.nx-bell*`, `.nx-notice*`), mobile bottom nav + sheet (`.nx-bottom-*`, `.nx-sheet-backdrop`), micro-animations and focus outlines |
| `dashboard.css` | 20.0 KB | `customer/dashboard.twig`, `customer/services/index.twig`, `customer/invoices/index.twig` (`<link>` inside `block content`) | service cards (`.dash-card*`), view toggle, facts/copy buttons, sparklines, labels + dialog (`.dash-dialog`), filter bar, widgets (`.dash-widget*`, `.dash-panel`, `.dash-list`, `.dash-figures`, `.dash-status`), customize panel, onboarding, payment timeline, spending chart, bulk bar |
| `empty-states.css` | 2.6 KB | every layout | `.nx-empty*` (macro `macros/empty.twig`) incl. website overrides |
| `server.css` | 3.6 KB | every layout | resource graphs, template choice, DNS table |
| `orders.css` | 1.6 KB | every layout | billing cycle options, cart item, website cycle select |
| `games.css` | 7.5 KB | every layout | game cards (website + store), game header, software select, admin presets |
| `live.css` | 7.0 KB | every layout when signed in (`live/_head.twig`) | live dot, task list, `<progress>`, game console, "play now" panel, mod installer |
| `support.css` | 4.5 KB | support pages | help center (website tokens), ticket attachments, rating |
| `catalog.css`, `performance.css`, `ai.css`, `marketing.css`, `website.css` | 3.3 / 1.6 / 2.2 / 5.7 / 34.5 KB | admin / website only | not part of the customer shell |

Every customer page loads `app + server + orders + games + shell + empty-states + live` = **81 KB of uncompressed CSS**, of which `games.css`, `orders.css` and `server.css` are relevant on a handful of pages. Selectors are flat BEM-ish class names with three competing prefixes for the same concepts: legacy (`.card`, `.badge`, `.btn`), portal (`.p-card`, `.p-stat`, `.p-tabs`, `.p-chip`) and shell/dashboard (`.nx-*`, `.dash-*`).

### 2.2 CSS custom properties (`app.css` `:root`)

| Group | Light | Dark (`@media (prefers-color-scheme: dark)` for `:root:not([data-theme="light"])` **and** `:root[data-theme="dark"]`, duplicated verbatim) |
|---|---|---|
| Brand (overridden by `/branding.css`) | `--brand-primary #6d28d9`, `--brand-secondary #0f172a`, `--brand-accent #22d3ee` | same |
| Surfaces | `--bg #f4f5fa`, `--surface #fff`, `--surface-2 #f8f9fc`, `--border #e3e6ef` | `--bg #0b1020`, `--surface #121a2e`, `--surface-2 #0f1628`, `--border #23304d` |
| Text | `--text #172033`, `--text-muted #5f6b85` | `#e6eaf4`, `#94a0bb` |
| Sidebar | `--sidebar-bg var(--brand-secondary)`, `--sidebar-text #cbd3e6`, `--sidebar-active #fff` | `--sidebar-bg #0a0f1d` |
| Semantic | `--success #15803d/--success-bg #dcfce7`, `--warning #a16207/#fef3c7`, `--danger #b91c1c/#fee2e2`, `--info #1d4ed8/#dbeafe`, `--neutral-bg #eceff5` | `#4ade80/rgba(34,197,94,.15)`, `#facc15/rgba(234,179,8,.15)`, `#f87171/rgba(239,68,68,.15)`, `#93c5fd/rgba(59,130,246,.15)`, `#1c2640` |
| Shape | `--radius 10px`, `--shadow 0 1px 2px rgba(15,23,42,.06), 0 4px 14px rgba(15,23,42,.05)` | same |
| Fonts | `--font "Inter", "Segoe UI", system-ui, …` (Inter is **not shipped**, it is only used when installed on the device), `--mono ui-monospace, …` | same |
| Portal scope (`.portal`) | `--p-grad` (135° primary → `#3b5bfd` → accent), `--p-tint` (primary 15 %), `--p-radius 14px` | same |
| Mobile scope | `--nx-bottom-nav 64px`, `--nx-bottom-offset` | same |
| Per feature | `.server-graphs` (`--series-1/2`, `--graph-grid`), `.dash-color-*` (`--label`), `input[type=range]` (`--range-fill`) | |

There is **no spacing scale, no typography scale, no z-index scale and no motion tokens**: paddings are literal rem values (`.38rem .5rem`, `.9rem 1.25rem`, `1.1rem 1.25rem`, …), font sizes are literals (`.72rem`–`1.7rem`, >25 distinct values in `app.css` alone), radii mix `6/7/8/9/10/11/12/14/16/18px` and `999px`, z-indexes are `5, 20, 40, 45, 50, 55, 60`. `color-scheme` is set per theme (native form controls follow the theme).

### 2.3 Theme mechanism

* `View::globals()` puts `theme` (`light` | `dark` | `system`) on `<html data-theme>` (`layouts/base.twig`): the cookie `nx_theme` wins, otherwise the branding setting `branding.default_theme`.
* `app.js` (`[data-theme-toggle]`) flips the attribute client-side and writes the cookie `nx_theme=<light|dark>; path=/; max-age=1y; SameSite=Lax[; Secure]`. The server re-reads the cookie on the next request, so there is no flash of the wrong theme. `system` means the `prefers-color-scheme` media query decides.
* The palette command "Toggle dark mode" (`run: 'theme'`) clicks the toggle. The toggle is hidden on ≤ 768 px (`shell.css`), the palette keeps it reachable.
* The dark palette is **duplicated** (media query block + attribute block) and uses different hues from the brief (`#0b1020` vs `#080B16`, `#121a2e` vs `#121A2B`, border `#23304d` vs `#25334D`).

### 2.4 Icons

`resources/views/macros/icons.twig` – one macro `i.icon(name, class)` that renders a 24×24 stroke SVG (`stroke-width 1.8`, `aria-hidden="true" focusable="false"`, class `icon`) via a 64-branch `if/elseif` chain; unknown names render a dot. Icon names in use: `dashboard services support user shield wallet invoice cart transactions code chat server headset globe grid search menu copy refresh logout theme key box coins info edit link arrow pulse gift admin users tag plug cpu gear palette mail file card sliders clock list x-circle bell network home trend alert chevron check layers gamepad cloud star zap lock upload rocket database coffee percent ban arrow-right`. Each use inlines the full SVG (no sprite); `partials/shell/palette.twig` and `bell.twig` additionally embed `<template data-cp-icon>` / `<template data-bell-icon>` copies for JS-rendered rows. `customer/services/_macros.twig` has separate OS logos (`m.os_logo`). Sizes are set per context (`.p-nav-icon .icon 18px`, `.p-stat-icon .icon 22px`, …). Style is already Lucide-like (rounded line icons), so a Lucide-style set can replace it one-to-one.

### 2.5 Existing components

| Component | Markup / macro | CSS | JS | Notes |
|---|---|---|---|---|
| App shell | `layouts/customer.twig` (`.app` > `aside.sidebar.p-sidebar#portal-sidebar` + `.main` > `header.topbar.p-topbar` + `main.content.p-content`), `layouts/admin.twig` (same skeleton, `.admin-portal`, `.p-nav-compact`) | `app.css` | `app.js` (`[data-sidebar-toggle]`: ≤ 900 px toggles `.is-open`, else toggles `.is-collapsed` which **hides the sidebar completely**, not persisted, see `collapsed-dashboard.png`) | Admin and customer sidebars are hand-written lists; the admin layout has a `link()` macro, the customer layout repeats `<a href class="{{ active(...) }}"><span class="p-nav-icon">…</span>Label</a>` 20 times. |
| Top bar | search form `.p-search[data-palette-trigger]`, `.topbar-actions` (cart link, bell, theme toggle, avatar link to `/account/profile`, logout form) | `app.css` | `palette.js` (hijacks the field) | No profile dropdown (avatar is a plain link, logout is a separate icon button); admin topbar differs (status + customer-area icons, role under the name). |
| Cards | `.card` (+ `.card-header/.card-body/.card-footer`), `.p-card` (portal, 14 px radius, no margin), `.dash-card` (service card), `.p-stat` (KPI), `.product-card`, `.game-card` | `app.css`, `dashboard.css`, `games.css` | – | Three card families with different padding and radius; `.portal .card` is restyled to the portal radius. |
| KPI | `.stat*` (admin), `.p-stat` (+ `.p-stat-icon/-label/-value/-hint`), `.perf-card` | `app.css`, `performance.css` | `motion.js` counts `[data-count-to]` up (used on the admin dashboard only) | The customer dashboard "Kennzahlen" uses `.p-stat` for Support PIN, product count, monthly costs. |
| Badges | `.badge` + `.badge-success/-warning/-danger/-info/-neutral`, `.badge-sentence`, `.badge-live` (pulsing dot) via filter `status_class` | `app.css`, `shell.css` | `live.js` swaps `badge-*` classes on `[data-live-field="status"]` | `text-transform: capitalize` on every badge (wrong for German sentences, hence `.badge-sentence`). |
| Tables | `.table-wrap > table.table` (uppercase `th`, `.actions`, `.text-right`), `.empty` cell, `.dash-table` | `app.css` | – | Horizontal scroll only; no column priorities or stacked mobile layout (`mob-invoices-mobile.png`). |
| Forms | `macros/forms.twig`: `input, textarea, select, checkbox, multiselect, secret, settings_fields` (ids `f-<name>`, `old()`/`error()` aware, labels translated inside the macro) | `app.css` (`.form-row`, `.form-grid`, `.filters`, `.input-group`, `.help`, `.field-error`, `.is-invalid`, `.checkbox`) | `app.js` (`data-autosubmit`, range sliders, `data-output`) | No switch/toggle, no radio group, no fieldset styling, no inline validation hints beyond `.field-error`. |
| Buttons | `.btn` + `-primary/-danger/-success/-outline/-link/-sm/-block/-gradient/-light/-ghost`, `.icon-btn`, `.p-icon-btn` (40 px), `.p-mini-btn`, `.dash-copy`, `.dash-label-btn`, `.dash-move`, `.cp-close`, `.nx-toast-close` | `app.css`, `dashboard.css`, `shell.css` | – | `.portal .btn-primary` is overridden to the gradient; six icon-button variants. |
| Alerts | `.alert` + `-success/-error/-warning/-info`, `.p-notice`, `.p-status-notice`, `.flash-stack` (auth pages only) | `app.css` | `app.js` auto-hides `.alert-success[data-autohide]` | |
| Toasts | `partials/shell/toasts.twig` (`.nx-toasts[data-toasts]`, one `.nx-toast` per flash, server-rendered) | `shell.css` | `shell/navigation.js` (close button, timers, live regions, `window.NebrixToast.show(type, text)`) | Good baseline; keep. |
| Confirmations | `<form data-confirm="…">` → `window.confirm()` in `app.js`; `data-confirm-action`/`data-confirm-reset` handled by `dashboard/bulk.js` and `layout.js` | – | `app.js` | No styled confirmation dialog; native browser dialog is not themeable and not translatable beyond the message. |
| Dialogs | `<dialog class="cp">` (palette), `<dialog class="dash-dialog">` (labels, `customer/services/_label_dialog.twig`), `<dialog class="ai-dialog">` (admin) | `shell.css`, `dashboard.css`, `ai.css` | `palette.js`, `dashboard/labels.js` | Three independent dialog styles; no shared modal component. |
| Dropdowns | notification panel `.nx-bell-panel` (custom, `hidden` attribute, Escape/outside-click, focus return) | `shell.css` | `shell/notifications.js` | The only dropdown; no generic menu component. `<details>` is used for inline "Edit" forms on the team page. |
| Tabs | `.tabs a` (link tabs), `.p-tabs > .p-tab[data-tab]` + `[data-tabs]` (dashboard service groups), `.server-graphs .tabs .tab` | `app.css`, `server.css` | `app.js` (click only; no arrow-key handling, `aria-selected` set but no `tabindex` roving) | |
| Chips/filters | `.p-chips > .p-chip` (store groups), `.filters` (inline form), `.dash-filter` (service search + tag select) | `app.css`, `dashboard.css` | `labels.js` instant filter | |
| Pagination | `partials/pagination.twig` (`nav.pagination`, prev/next arrows, ±3 pages, `total`) | `app.css` | – | Used by transactions and notifications. |
| Empty states | `macros/empty.twig`: `nxe.state({icon, title, text, action, secondary, compact})`, `nxe.row(colspan, …)` | `empty-states.css` | – | Used on orders, tickets, transactions, SSH keys, team, API tokens, payment methods, gift cards, referrals, partner, notifications and all admin lists; **not** on the dashboard widgets, the service list (`.p-empty`), the invoice list (`.empty` cell), the cart or the store. |
| Skeletons | `.nx-skeleton`, `.nx-skeleton-row/-icon/-lines/-line` | `shell.css` | built by `palette.js` and `notifications.js` only | No page-level skeletons; the sparklines show "–" while loading. |
| Command palette | `partials/shell/palette.twig` (`<dialog data-palette>`, combobox + listbox, groups, status live region, footer hints) | `shell.css` | `shell/palette.js` (19 KB: Ctrl/Cmd+K, `/`, debounce, abort, cache, recents in `localStorage` `nx.palette.<uid>`, "pick a server" mode, `#service-actions` highlight) | Searches services, domains, invoices, tickets, orders (`GET /search`, `src/Shell/CommandSearch.php`) + menu pages + commands. |
| Notification bell | `partials/shell/bell.twig` | `shell.css` | `shell/notifications.js` (feed, mark read, read-all, badge refresh) | |
| Mobile nav | `partials/shell/bottom_nav.twig` (5 targets) + sidebar as bottom sheet | `shell.css` | `shell/mobile.js` (inert background, focus trap, Escape) | Good baseline; keep. |
| Motion | `shell.css` (`prefers-reduced-motion` blocks, view transitions) | | `shell/motion.js` (count-up) | |
| Live status | `[data-live-service][data-live-field=status|power|tasks]`, `live/_power.twig`, `live/_tasks.twig` | `live.css` | `live.js` (SSE `/live/stream` with polling fallback `/live/status`) | |
| Progress | `.progress` + `.progress-N` classes, `<progress class="dash-progress">`, `<progress class="live-progress">` | `app.css`, `dashboard.css`, `live.css` | | |
| Timeline | `.timeline` (admin), `.dash-timeline` (upcoming payments), `.st-timeline` (status) | | | Three timelines. |
| Copy to clipboard | `[data-copy]` in `app.js` (`navigator.clipboard` only) **and** `m.copy()` + `dashboard/cards.js` (with fallback and live region) | | | Duplicate implementations. |

### 2.6 JavaScript modules loaded by `layouts/customer.twig`

`app.js` (5.9 KB: confirm, theme, sidebar toggle, tabs, copy, reveal, autosubmit, range sliders, flash auto-hide, palette-history cleanup on `/login`), `shell/palette.js` (19 KB), `shell/navigation.js` (8.9 KB: prefetch via speculation rules **and** toasts), `shell/notifications.js` (7.7 KB), `shell/motion.js` (3.6 KB), `shell/mobile.js` (3.1 KB), `live.js` (8 KB, only starts when `[data-live-service]` exists) = **56 KB** on every page, all `defer`, all IIFEs without a shared helper (each re-implements `parse JSON from data attribute`, `fetch with CSRF`, `escape key handling`, `focus return`). Page-specific: `dashboard/cards.js`, `sparklines.js`, `labels.js`, `layout.js`, `bulk.js`, `server-graphs.js`, `console.js`, `game-console.js`, `game-panel.js`, `game-software.js`, `support.js`, `catalog.js`, `rum.js` (Web Vitals beacon when sampled).

DOM contracts that the modules and the tests rely on (must survive the redesign or be migrated together): `[data-shell][data-prefetch]`, `#portal-sidebar`, `.p-nav a[href]` (palette collects "Pages" from it; `.is-active` is focused by `mobile.js`), `.app > .main` (made `inert` while the sheet is open), `.sidebar`/`.p-sidebar` (`app.js` toggle), `[data-sidebar-toggle]`, `[data-theme-toggle]`, `[data-palette-trigger]`/`[data-palette-open]`/`[data-palette-kbd]`, `[data-bell*]`, `[data-toasts]`/`[data-toast]`, `[data-sheet-toggle]`/`[data-sheet-backdrop]`/`[data-bottom-nav]`, `[data-tabs]`/`[data-tab]`/`.p-tab-count`, `[data-copy]`/`[data-reveal]`/`[data-confirm]`, `form[action$="/action"]` + `.card` (palette highlight), `[data-live-service]`, `[data-count-to]`. Feature tests assert literal markup for: `nx-bottom-nav`/`nx-bottom-link`/`data-sheet-toggle` (`MobileNavigationTest`), `nx-toasts`/`nx-toast-<type>` with `role` (`NavigationTest`), `data-bell-badge` (`NotificationCenterTest`), `data-palette*` (`CommandPaletteTest`), `nx-empty*` (`EmptyStateTest`), `badge badge-success badge-live`, `data-count-to`, the reduced-motion blocks in `shell.css` and `motion.js` (`MotionTest`), `data-shell data-prefetch` and the CSP (`NavigationTest`).

## 3. Inventory of customer-facing pages

All routes below require `auth` + `verified` unless marked. "Nav" = where the page is reachable today (S = sidebar entry, B = bottom nav, T = top bar, P = palette command, D = dashboard, – = only via links on other pages).

### 3.1 Core (`config/routes.php`)

| Route | Controller::action | Template | Purpose | Nav |
|---|---|---|---|---|
| `GET /dashboard` | `Customer\DashboardController::show` | `customer/dashboard.twig` + `customer/dashboard/_*.twig` | start page: notices, profile card, 9 widgets | S, B, brand link |
| `POST /dashboard/layout`, `/layout/reset`, `/onboarding/dismiss` | `DashboardController::saveLayout/resetLayout/dismissOnboarding` (`config/routes/dashboard.php`) | – | widget order/visibility, checklist | D |
| `POST /account/support-pin` | `DashboardController::regenerateSupportPin` | – | new support PIN | D (key figures) |
| `GET /store`, `GET /store/{slug}`, `POST /store/{slug}` | `Customer\StoreController::index/show/order` | `customer/store/index.twig`, `order.twig` (+ `_server_choices`, `_software_choice`) | catalog by group/game, configurator, order | S ("Jetzt bestellen" group links `/store?group=…`), T search fallback, P |
| `GET /services`, `GET /services/{id}` | `Customer\ServiceController::index/show` | `customer/services/index.twig` (+ `_card`, `_table`, `_label_dialog`, `_bulk_results`), `show.twig` (+ `_game_server`, `_server_features`, `_addons`) | service list (cards/table, search, tags, bulk), service page (overview, actions, console, package, credentials, cancel link, add-ons, server features) | S, B |
| `GET /services/{id}/credentials` | `ServiceController::credentials` | `customer/services/credentials.twig` | access data (team perm `services.credentials`) | – |
| `POST /services/{id}/action` | `ServiceController::action` | – | provisioner action (start/stop/reinstall/…; `partials/service_actions.twig`) | – |
| `GET /services/{id}/console`, `POST …/console/session` | `ServiceController::console/consoleSession` | `customer/services/console.twig`, `partials/console.twig` | noVNC console | – |
| `POST /services/{id}/cancellation/withdraw` | `ServiceController::withdrawCancellation` | – | take back a cancellation | – |
| `GET/POST /services/{id}/package`, `…/package/withdraw`, `…/package/configure` | `Customer\PackageController` | `customer/services/package.twig` | upgrade/downgrade, configurator change | – |
| `GET /orders` | `ServiceController::orders` | `customer/orders.twig` | order list | S |
| `GET /tickets`, `/tickets/create`, `POST /tickets`, `GET /tickets/{id}`, `POST …/reply`, `…/close` | `Customer\TicketController` | `customer/tickets/index.twig`, `create.twig`, `show.twig` (+ `_attachments`, `_upload`) | support tickets | S (when `system.tickets_enabled`), B, P |
| `GET /invoices`, `POST /invoices/top-up`, `GET /invoices/{id}`, `…/pdf`, `…/xml`, `POST …/pay`, `GET …/return/{gateway}` | `Customer\InvoiceController` | `customer/invoices/index.twig` (+ `_spending.twig`), `show.twig` | invoice list + spending chart + credit top-up + bulk pay, invoice detail with gateway buttons, documents | S ("Rechnungen"), S ("Guthaben aufladen" → `/invoices#top-up`), B, P |
| `GET/POST /account/profile` | `Account\ProfileController` | `account/profile.twig` | contact/billing data, language, auto-pay from credit | S (labelled "Einstellungen"/"Settings"), T avatar |
| `GET /account/security`, `POST /account/password`, `GET /account/two-factor/setup`, `POST …/enable`, `…/disable`, `…/recovery-codes`, `POST /account/sessions/logout-others` | `Account\SecurityController` | `account/security.twig`, `two_factor_setup.twig` | password, 2FA, sessions, login history | S, P ("Change password") |
| `GET /account/api-tokens`, `POST …`, `POST …/{id}/revoke` | `Account\ApiTokenController` | `account/api_tokens.twig` | personal API tokens | S (when `api.enabled` and `api.customer_tokens` or staff) |
| `GET /account/discord/connect`, `…/callback`, `POST …/unlink` | `Account\DiscordController` | – | Discord link | D (community widget) |
| `GET /account/referrals` | `Account\ReferralController::index` | `account/referrals.twig` | referral link, stats | S (when `referral.enabled`) |

### 3.2 Area route files (`config/routes/*.php`)

| Route | Controller::action | Template | Purpose | Nav |
|---|---|---|---|---|
| `GET /search?q=` (`shell.php`) | `Shell\SearchController::customer` | JSON | palette search | T/P |
| `GET /transactions` (`shell.php`) | `Shell\TransactionController::index` | `customer/transactions.twig` | payments and refunds, paginated | S |
| `GET /notifications`, `/notifications/feed`, `POST …/read-all`, `…/{id}/read`, `…/{id}/open` (`shell.php`) | `Shell\NotificationController::customer*` | `shell/notifications.twig` | in-app notification center | S ("Benachrichtigungen"), T bell |
| `GET/POST /account/notifications` (`support.php`) | `Support\NotificationController::show/update` | `account/notifications.twig` | **e-mail/Discord notification preferences per event** | – (link on the notifications page, P "E-mail notification settings", onboarding step) |
| `GET/POST /account/communication` (`marketing.php`) | `Marketing\CommunicationController` | `account/communication.twig` | newsletter + review invitation opt-in | S ("E-Mail-Einstellungen"/"E-mail preferences", only when `newsletter.enabled` or `reviews.enabled`) |
| `GET /account/payment-methods`, `POST …/add`, `GET …/return`, `POST …/autopay`, `…/{id}/default`, `…/{id}/remove` (`core.php`) | `Account\PaymentMethodController` | `account/payment_methods.twig` | saved Stripe methods, autopay switch | S (when Stripe + `payments.stripe.saved_methods`) |
| `GET /account/team`, `POST …`, `…/{id}/update`, `…/{id}/remove`, `…/memberships/{id}/leave`, `GET /team/invitations/{token}`, `POST …/accept` (`core.php`) | `Account\TeamController` | `account/team.twig`, `team_invitation.twig` | team members, permissions, memberships | S |
| `GET /account/gift-cards`, `POST …/redeem`, `…/buy` (`finance.php`) | `Account\GiftCardController` | `account/gift_cards.twig` | redeem/buy gift cards | S (when `giftcard.enabled`) |
| `GET /account/partner`, `POST …/join`, `…/details`, `…/payout`, `GET …/statement` (`finance.php`) | `Account\PartnerController` | `account/partner.twig` | partner program, payouts | S (when `partner.enabled` and `referral.enabled`) |
| `GET /account/ssh-keys`, `POST …`, `…/{id}/delete` (`server.php`) | `Server\SshKeyController` | `account/ssh_keys.twig` | SSH public keys | S |
| `GET /services/{id}/dns`, `POST …/dns/records`, `…/update`, `…/delete` (`server.php`) | `Customer\DnsController` | `customer/services/dns.twig` | DNS records of a domain | service page |
| `GET/POST /services/{id}/snapshots`, `…/rollback`, `…/delete`; `GET …/graphs`, `…/graphs.json`; `GET/POST …/rdns`, `…/rdns/delete` (`server.php`) | `Customer\ServerController` | `customer/services/snapshots.twig`, `graphs.twig`, `rdns.twig`, `partials/server_graphs.twig` | snapshots/backups, resource graphs, reverse DNS | service page (`_server_features.twig`) |
| `GET /services/{id}/sparkline.json`, `POST …/labels`, `POST /services/bulk`, `POST /invoices/bulk-pay` (`dashboard.php`) | `Customer\ServiceCardController`, `BulkController` | – | mini graphs, labels, bulk actions | cards |
| `GET /services/{id}/game-console`, `POST …/session`, `GET …/play-status`, `GET /services/{id}/mods`, `POST …/mods/install`, `…/{mod}/remove` (`live.php`); `GET /live/stream`, `/live/status` | `Customer\GameServerController`, `ModController`, `LiveController` | `customer/services/game_console.twig`, `mods.twig`, `live/_*.twig` | game console, mods, live status | service page |
| `GET/POST /services/{id}/software` (`games.php`) | `Customer\GameSoftwareController` | `customer/services/software.twig`, `game/_software_change.twig` | change server software | service page |
| `GET /cart`, `POST /cart/items`, `…/{id}`, `…/{id}/remove`, `/cart/coupon`, `/cart/checkout` (`orders.php`) | `Customer\CartController` | `customer/cart/index.twig` | cart, coupon, checkout | T cart icon, store |
| `POST /services/{id}/addons`, `GET/POST …/addons/{addon}/cancel`, `POST …/cancel/withdraw`, `POST …/cycle`, `…/cycle/withdraw` (`orders.php`) | `Customer\AddonController` | `customer/services/addon_cancel.twig`, `_addons.twig` | add-ons, billing cycle change | service page |
| `GET /help`, `/help/search`, `/help/suggest`, `/help/{category}`, `/help/{category}/{article}`, `POST /help/articles/{id}/vote` (`support.php`, public) | `Support\HelpController` | `help/*.twig` **extends `layouts/website.twig`** | help center | S (when `support.help_center_enabled`), B fallback |
| `GET/POST /help/assistant`, `POST …/clear` | `Customer\AssistantController` | `help/assistant.twig` (website layout) | AI assistant | help center |
| `GET /tickets/{id}/attachments/{attachment}`, `POST /tickets/{id}/rating` (`support.php`) | `Support\TicketController` | – | attachment download, rating | ticket page |
| `GET /status`, `/status.json` (public), `/status/subscribe…` | `StatusController`, `Support\StatusSubscriptionController` | `status/index.twig` **extends `layouts/status.twig`** | public status page | S, B fallback, admin topbar |
| `GET/POST /cancel-contract`, `/withdraw-contract` (public, no auth) | `ContractController` | `contract/*.twig` | § 312k cancellation button, withdrawal | sidebar footer, service page "Cancel this contract" |
| `GET /r/{code}` (public) | `Account\ReferralController::visit` | – | referral link | – |
| `GET /login`, `/register`, `/two-factor`, `/password/*`, `/email/verify*` (guest/auth) | `Auth\*` | `auth/*.twig` extends `layouts/auth.twig` | authentication | – |

### 3.3 Mapping of the target navigation onto existing routes

| Target group / entry | Existing route(s) | Status |
|---|---|---|
| OVERVIEW · Dashboard | `/dashboard` | exists |
| PRODUCTS · My Services | `/services` (+ `/services/{id}` and sub-pages) | exists; shared services are part of the list ("Mit mir geteilt") and must stay |
| PRODUCTS · Orders | `/orders` | exists (list only, no detail page; items link to services) |
| FINANCES · Wallet | **no `/wallet` route.** Credit balance lives on `/invoices` (header + `#top-up` form `POST /invoices/top-up`), `/dashboard` (credit widget: balance, auto-pay info, last 3 ledger entries via `CreditService::history`), `/transactions`, `/account/gift-cards` (redeem adds credit) and the sidebar entry "Top up credit" → `/invoices#top-up` | **gap**: decide between (a) a new `GET /wallet` page (controller + template) that aggregates balance, top-up form, auto-pay switch (`auto_pay_credit` currently on `/account/profile`), gift-card redemption, full ledger history, or (b) "Wallet" = `/invoices#top-up` as today. The plan proposes (a) with all existing POST routes untouched; see `REDESIGN_PLAN.md` §Phase 5. |
| FINANCES · Invoices | `/invoices`, `/invoices/{id}` | exists |
| FINANCES · Transactions | `/transactions` | exists |
| SUPPORT · Support Tickets | `/tickets` | exists (setting `system.tickets_enabled`) |
| SUPPORT · Help Center | `/help` | exists but renders in the **public website layout** (`help-*` screenshots: dark marketing site with its own header/footer, `desk-help.png`) – leaves the app shell |
| SUPPORT · System Status | `/status` | exists, own `layouts/status.twig` (`desk-status.png`) – leaves the app shell; the dashboard has a compact status widget (`_news.twig`) |
| ACCOUNT · Profile | `/account/profile` | exists; today labelled "Settings"/"Einstellungen" in the sidebar |
| ACCOUNT · Settings | – | **gap**: no separate settings page. Candidates that are settings today: language + auto-pay-from-credit (on `/account/profile`), dashboard layout (`/dashboard?customize=1`), theme (cookie). Options: label `/account/profile` "Profile" and make "Settings" a page that groups language, theme, auto-pay, dashboard reset – or drop the entry. |
| ACCOUNT · Security | `/account/security` | exists |
| ACCOUNT · Team | `/account/team` | exists |
| ACCOUNT · Notifications | `/notifications` (in-app center) and `/account/notifications` (e-mail/Discord preferences) | both exist; today one sidebar entry "Notifications" → `/notifications`, preferences only linked from there |
| ACCOUNT · SSH Keys | `/account/ssh-keys` | exists |
| ACCOUNT · Email Settings | `/account/notifications` (per-event e-mail/Discord) **and** `/account/communication` (newsletter/reviews, conditional) | exists in two pages; the sidebar today calls `/account/communication` "E-mail preferences". Proposal: "Email Settings" → `/account/notifications` with a link/tab to `/account/communication` (or merge the newsletter block into the notifications page in phase 5 without changing routes). |
| ACCOUNT · API Access | `/account/api-tokens` | exists (conditional on `api.enabled` + `api.customer_tokens`/staff) |
| ACCOUNT · Referral Program | `/account/referrals` (conditional `referral.enabled`) | exists; related conditional pages **not in the target list**: `/account/partner` (partner program), `/account/gift-cards`, `/account/payment-methods` – they must keep a navigation entry (proposed: Payment methods under FINANCES, Gift cards under FINANCES, Partner program under ACCOUNT next to Referral). |
| not in the target list but in today's sidebar | "Order now" group links `/store?group=<key>` (5 entries from `ProductCategory::groups()`), "Administration" `/admin` (staff), footer links `/cancel-contract`, `/withdraw-contract` | must stay reachable: quick actions + "Order" button in the top bar/sidebar, staff link in the profile dropdown, legal links in the sidebar footer (§ 312k requires the cancellation button to be easy to find). |

Top-bar targets: global search (`/search`, exists), cart (`/cart`, exists; no item count is shown today – `StoreController` passes `cart_count` (`CartService::count()`) only to the store page), notifications (exists), theme selection (toggle exists, no light/dark/system menu), profile dropdown (does not exist), logout (`POST /logout`, exists).

## 4. Data and APIs available for the redesigned dashboard

| Need | Source today | Notes |
|---|---|---|
| Welcome: name, customer number, status, registration date, balance | `auth_user.displayName`, `auth_user.id` (shown as `C<id>`), `auth_user.status`, `attributes.created_at`, `auth_user.creditBalance` | all on the user object, no query |
| KPI active services | `ServiceRepository::forUser($id)` filtered by status (`DashboardWidgets::data`, `product_count` counts all non-terminated) | counts by status need a small `COUNT(*) GROUP BY status` on `nx_services` (own) + `TeamService::sharedServices()` for shared |
| KPI wallet balance | `auth_user.creditBalance` (cached on the user row, ledger `nx_credit_ledger`) | |
| KPI open invoices | `DashboardController::show` loads unpaid invoices (`nx_invoices status='unpaid'`) with totals | count + sum available |
| KPI open tickets | `DashboardWidgets` → `COUNT(*) FROM nx_tickets WHERE user_id=? AND status<>'closed'` | |
| Trends | **no history tables for counts**; `SpendingChart` (paid invoices per month, last 12 months) and `CreditService::history()` are the only time series. "Trends only where history exists" → spending trend on the wallet/finance card only. |
| Quick actions | `/store?group=server`, `/store?group=web`, `/store?category=domain`, `/tickets/create`, `/invoices#top-up` | all existing |
| Service category grid | `ProductCategory::groups()` (server/gameserver/teamspeak/web/more) and `ProductCategory::labels()` (vps, lxc, dedicated, webhosting, domain, minecraft (= all games), teamspeak, nextcloud); counts via `ServiceCards::build()` grouped (`by_group`); orderable categories via `ProductRepository::orderable($customerGroupId)` | the brief's categories (Dedicated, VPS/KVM, Minecraft gameservers, webhosting, domains, TeamSpeak, additional) map to `ProductCategory` constants; LXC can be merged into "VPS/KVM" or shown as its own tile |
| My services overview | `ServiceCards::listing()` / `build()` (cards incl. shared, labels, addresses, sparklines) | |
| Financial overview | unpaid invoices (controller), `UpcomingPayments::forUser()` (open invoices + estimated renewals with payer: credit/saved method/manual), `credit.auto_pay`, `CreditService::history()`, `TransactionController` query (`nx_transactions` by `user_id`), `PaymentMethodRepository::defaultFor()`, `SpendingChart` | |
| Activity feed | **no unified activity table.** Candidate sources: `nx_orders` (created/paid, `created_at`), `nx_transactions` (payments/refunds), `nx_invoices` (`paid_at`, `created_at`), `nx_services` (`provisioned_at`, `suspended_at`, `terminated_at`, `cancelled_at`, `cancel_at`), `nx_service_changes` (package changes), `nx_cancellations`, `nx_tickets`/`nx_ticket_messages` (`updated_at`, staff replies), `nx_credit_ledger`, `nx_user_notifications` (already an event stream per user: invoice created, payment received, service ready/suspended, ticket reply/closed, maintenance, incident, order review, team invitation accepted – deduped, translated via `title_key` + `params`), `nx_audit_log` (actor-based; customer actions such as `service.action`, `service.labels_updated`, `account.support_pin_renewed` are logged with `actor_id` = customer) | the cheapest correct feed is a `UNION` of a handful of per-table queries scoped to `user_id` (or reuse `nx_user_notifications` for everything that already produces one); renewals = invoices of type `renewal` + service `next_due_at` moves |
| System status | `StatusService::banner()` (active incidents/maintenance within 72 h, used for the alert), `StatusService::overview()` (state, groups/components, active, upcoming, history), `/status.json` | the compact component can reuse `_news.twig` data |
| Notifications | `notifications_unread('customer')`, `/notifications/feed` | |
| Customer group | `auth_user.customerGroupId` → `CustomerGroupRepository` (`can_order`, `can_manage_services`, `discount_bp`) | `can_order=false` must hide/disable order quick actions as the store does |
| Team sharing | `TeamService::sharedServices($user)`, `sharedInvoices($user)`, `memberships()`; permissions `services.view`, `services.manage`, `services.credentials`, `billing` | shared services appear in the list, in search, in bulk actions (with `services.manage`) and shared invoices on `/invoices` – must remain visible after the redesign |
| Settings that switch features | `system.tickets_enabled`, `support.help_center_enabled`, `referral.enabled`, `partner.enabled`, `giftcard.enabled`, `newsletter.enabled`, `reviews.enabled`, `api.enabled`, `api.customer_tokens`, `payments.credit.enabled`, `payments.stripe.enabled`, `payments.stripe.saved_methods`, `billing.auto_pay_credit`, `dashboard.sparklines`, `dashboard.upcoming_days`, `shell.prefetch`, `shell.notification_days`, `live.sse_enabled`, `live.poll_seconds`, `blog.enabled`, `branding.*` | every conditional sidebar entry today is driven by one of these |

Query budget to respect: `tests/Feature/Performance/QueryCountTest.php` asserts `/dashboard` ≤ 26 statements (and at most +1 between two renders), `/services` ≤ 10 and stable, `/store` ≤ 12.

## 5. Business logic and workflows the UI must keep intact

* **Ordering**: store → product page (GET forms for configurator/cycle/coupon, POST `/store/{slug}` or `/cart/items`) → cart (`/cart`, coupon, bundle discounts, terms checkbox, review consent) → `POST /cart/checkout` → invoice → payment. Customer group `can_order`, stock, promotions, game variants/software choice, server templates and SSH keys as order options.
* **Payments**: `/invoices/{id}` lists gateways from `GatewayRegistry::availableFor()`; `POST /invoices/{id}/pay` with `gateway` (Stripe Checkout, PayPal approval, credit) → provider redirect → `GET /invoices/{id}/return/{gateway}` (verified server-side) / webhooks. Bulk credit payment `POST /invoices/bulk-pay`. Saved methods + autopay on `/account/payment-methods`; auto-pay from credit switch on `/account/profile`. Credit top-up `POST /invoices/top-up`. Gift cards add credit. Never trust redirects – only the existing server-side verification.
* **Renewals**: `next_due_at`, renewal invoices, `UpcomingPayments` estimation, suspension on overdue (`status suspended`, "Pay the open invoice to reactivate it" on the service page).
* **Cancellations**: § 312k button (`/cancel-contract`, public, must remain prominently reachable; linked from the sidebar footer and the service page), withdrawal (`/withdraw-contract`), take-back `POST /services/{id}/cancellation/withdraw`, add-on cancellations with withdrawal.
* **Upgrades/downgrades**: `/services/{id}/package` (upgrade groups, configurator ranges, pending change with withdraw), billing cycle change `POST /services/{id}/cycle`.
* **Service actions**: `partials/service_actions.twig` posts `action` + optional fields to `POST /services/{id}/action` (confirmations via `data-confirm`, rate limit 10/5 min, audit log); bulk `POST /services/bulk`. Permission chain: owner or team member with `services.manage` **and** the owner's customer group `can_manage_services`.
* **Live status**: `[data-live-service]` badges/power dots/tasks, SSE `/live/stream` (per-tab id in `sessionStorage`), reload when a setup finishes; console (`/services/{id}/console`, noVNC, CSP extended by the WebSocket origin only on that page), game console (`/services/{id}/game-console`), play status, mods.
* **Server features**: snapshots, backups, graphs, rDNS, DNS records (domains), reinstall templates, SSH keys (`/account/ssh-keys`).
* **Tickets**: create/reply with attachments (`enctype="multipart/form-data"`, uploads served by controller), close, rating, help-center suggestions (`support.js`), inbound mail replies.
* **Team access**: invitations by token, permissions per member, service selection, "Accounts I am a member of", shared services/invoices everywhere.
* **Referrals/partner/gift cards**: links, qualification, payouts, statements.
* **API tokens**: scopes, lifetimes, IP allow-list, password confirmation, one-time display.
* **Security**: password change, TOTP setup/disable/recovery codes, sessions list + sign-out others, login history, Discord link.
* **Notifications**: in-app center + e-mail/Discord preferences + newsletter/review consents.
* **Shell**: command palette with server search, notification bell, toasts for flashes, prefetch, mobile sheet, theme cookie, support PIN, onboarding checklist, dashboard customization (`nx_dashboard_preferences`).

Security invariants: all authorization is server-side (`findForUser`, `TeamService::service()`, group checks), CSRF on every POST (`csrf_field()` / `X-CSRF-Token`), rate limits (`RateLimiter`), `no-store` pages, strict CSP. The redesign only changes markup/CSS/JS and must not touch these.

## 6. Observed UX problems and technical limitations

Numbered for reference from the plan. Screenshot names in parentheses.

1. **Navigation length and flat grouping** (`desk-dashboard.png`, `mobmenu-dashboard-mobile.png`): the customer sidebar renders up to 23 entries in three groups ("Start", "Profile", "Order now" + "Staff") plus two footer links. At 900 px height the "Order now" group is cut off and needs scrolling; "Profile" mixes account, finance and feature pages (Settings, Security, Team, Notifications, SSH keys, Top up credit, Invoices, Payment methods, Orders, Transactions, Refer a friend, Gift cards, Partner, API). The brief's four groups do not exist.
2. **No collapsed sidebar**: `[data-sidebar-toggle]` on desktop sets `.is-collapsed` = `display:none` (`collapsed-dashboard.png`) – the content jumps to full width, there is no icon rail, no tooltips, and the state is lost on the next page (not persisted; cross-document view transitions make the sidebar reappear with a jump).
3. **No profile dropdown / theme menu**: avatar links to the profile, logout is a separate icon, theme is a single toggle hidden on mobile; the top bar shows no cart item count.
4. **Duplicated financial information** on the dashboard (`desk-dashboard.png`): credit balance appears 3× (profile card, credit widget, "Monthly costs" area), open invoices 3× (yellow alert, "Offene Rechnungen" widget, "Anstehende Zahlungen" timeline lists the same invoices again), "Top up credit" 3× (profile icon, credit widget, sidebar). On `/invoices` the balance is shown twice more (`desk-invoices.png`).
5. **Oversized hero/profile card and widgets**: 116 px avatar with gradient halo, decorative radial glows, 4 px gradient top borders on three cards in a row (profile, onboarding, tabs); the onboarding checklist and the service tabs each take a full row; "Kennzahlen" presents the Support PIN as a KPI card. The mobile dashboard is ~4 300 CSS px long (`mob-dashboard-mobile.png`).
6. **KPI cards are not KPIs**: there is no "active services / wallet / open invoices / open tickets" row; counts live inside widget headers (`p-tab-count`), and `[data-count-to]` is unused on the customer side.
7. **Service tabs hide categories without services** behind clicks and show an empty tab bar ("Weitere Dienste" wraps to a second line at 1440 px); the empty-tab state uses `.p-empty` with gradient buttons instead of `macros/empty.twig`.
8. **Inconsistent cards/spacing/typography**: `.card` (10 px, 1.25 rem padding, margin-bottom) vs `.p-card` (14 px, no margin) vs `.dash-card`; headings `h1` 1.6 rem vs `.p-title` 1.4 rem vs `.a-hero h1` 1.7 rem; card titles 1 rem vs 1.05 rem vs 1.1 rem; uppercase `th` and `.stat-label` vs sentence-case `.p-stat-label`; service cards of different heights in one row (`desk-services.png`, webhosting card is mostly empty).
9. **Inconsistent buttons**: gradient primary (`.portal .btn-primary`), `.btn-gradient`, `.btn-light`, `.btn-ghost`, outline, link, six icon-button classes; the bulk bar's primary button is rendered at 55 % opacity while disabled, which looks broken (`desk-invoices.png`, `mob-invoices-mobile.png`).
10. **Weak or missing empty states**: service list uses `.p-empty` (text + button in a row), invoice list uses a plain `.empty` cell, cart uses `.empty`, dashboard panels use one-line "check" texts, store "no products" is a `.empty` cell; `macros/empty.twig` exists but covers only half of the pages. The invoices page always renders the bulk bar and a 12-month chart with 11 empty bars for a new customer (`desk-invoices.png`).
11. **Tables are not responsive**: `.table-wrap` only scrolls horizontally; on 390 px the invoice table shows two columns and the number wraps per character (`mob-invoices-mobile.png`); the security page prints raw user-agent strings in two 4-column tables (`mob-account_security-mobile.png`, `desk-account_security.png`); no column priority, no row actions menu, no stacked layout.
12. **Search coverage**: the palette searches services, domains, invoices, tickets, orders and menu pages (matches the brief) but the top-bar field without JS still posts to `/store?search=`; no search on help articles or transactions; no "recent" when storage is blocked.
13. **Contrast and legibility**: sidebar section labels `rgba(203,211,230,.55)` on `#0f172a` (≈ 3.3:1, below AA for small text); muted `.small` text at `.78rem`–`.8rem` on cards; link colour = brand colour (with a red brand every link in a card is red, `desk-dashboard.png`); `.badge` warning in dark mode `#facc15` on a 15 % tint is fine, but `.btn-light`/`.btn-ghost` assume a dark hero; `.cp-item[aria-selected]` relies on a 12 % tint only.
14. **Missing skeletons**: sparklines render "–" and an empty SVG until loaded; the bell and palette have skeletons, nothing else; no loading state on form submissions beyond the double-submit guard.
15. **Admin vs customer layout divergence**: two hand-written sidebars (`admin.twig` uses a `link()` macro, `customer.twig` inline anchors), different topbar actions, `.p-nav-compact` overrides, `.a-hero` admin dashboard hero vs `.p-profile` customer hero; status page and help center leave the shell entirely (different fonts/colours in the help center: `desk-help.png` is the dark marketing site).
16. **CSS size and duplication**: 81 KB CSS on every page, dark tokens duplicated, three card/timeline/dialog families, `games.css`/`orders.css`/`server.css` global although page-specific, website tokens (`--s-*`) leaking into `support.css`/`empty-states.css`; `dashboard.css` is linked inside `block content` (a `<link>` in `<body>`, blocks rendering late and is invalid in `<main>`).
17. **JS overlap**: toasts live in `navigation.js`; copy-to-clipboard exists in `app.js` and `dashboard/cards.js`; confirmations in `app.js`, `bulk.js`, `layout.js`; Escape/focus-return logic re-implemented in `palette.js`, `notifications.js`, `mobile.js`, `labels.js`; theme/sidebar toggles in `app.js` with no persistence; tabs in `app.js` without keyboard support.
18. **Icon system**: a 64-branch Twig macro inlines every SVG; JS-rendered lists need `<template>` copies per icon; no sprite, no size variants, several near-duplicates (`arrow`/`arrow-right`, `user`/`users`/`admin`, `services`/`layers`/`box`).
19. **Fonts**: Inter is referenced but not shipped (falls back to Segoe UI/system-ui → the screenshots show the system sans), `public/assets/fonts/` is absent, `preload_fonts()` scans `assets/fonts/critical/`.
20. **Page headers** are ad hoc (`.page-header` with `h1` + `.muted` paragraph with "← back" links inline); no breadcrumbs anywhere in the customer area (service sub-pages link back with "←").
21. **Status widget inconsistency**: the dashboard shows "Alle Systeme funktionieren" while a maintenance banner is displayed above it (`StatusService::overview()` counts a scheduled maintenance as upcoming, the banner shows it 72 h ahead) – fine logically but visually contradictory in one viewport.
22. **Dates and labels**: ticket subjects/notifications seeded in English appear in English inside a German UI (data, not UI – but the notification title keys are translated, the demo seed just used English); the customer number is `C<id>` (not a real customer number); "Kunde seit" uses the registration timestamp of the account.

## 7. Accessibility and performance baseline

**Present**: `lang` on `<html>`, `viewport-fit=cover`, `<main>` landmark (but **no skip link** in the panel layouts – only `layouts/website.twig` has `.site-skip`), `nav[aria-label]`, `role="search"`, `sr-only` labels on search fields, `aria-current="page"` on the bottom nav (**not** on the sidebar), `aria-hidden`/`focusable="false"` icons, `aria-label` on icon buttons, `role="status"`/`aria-live` for copy, filter and layout announcements, a modal `<dialog>` palette with combobox/listbox semantics, `inert` behind the mobile sheet, focus return after dialogs/dropdowns, visible `:focus-visible` outlines for buttons/chips/tabs/menu links (2 px brand colour, `shell.css`), `prefers-reduced-motion` handling in every animation (`MotionTest` enforces it), `prefers-color-scheme` + manual theme, native `<progress>` elements, tabular numerals on KPIs, `badge-live` dot + text (not colour alone). **Missing**: skip link, `aria-current` in the sidebar, keyboard-operable tabs (arrow keys/roving `tabindex`), accessible names for the view-toggle on mobile only via `sr-only` span, tooltips (none exist), `aria-describedby` for form help texts (`.help` is not linked to the input), error summary/`aria-invalid` on invalid fields (only a class), focus styles on inputs use `outline` with 45 % alpha, heading levels skip inside widgets (`h2` in cards after `h1`, but `h3` used for sub-blocks inconsistently), live-region announcements for sparkline loads, reduced-transparency handling of `backdrop-filter`.

**Performance**: server-rendered HTML, no framework, assets versioned by mtime hash, `Cache-Control` rules in the Docker image, Brotli, speculation-rule prefetch, cross-document view transitions, Web Vitals RUM (`rum.js` + `POST /rum`, sampled, admin page `/admin/performance`), query budgets in `QueryCountTest`, catalog cache, image variants (`picture()` helper). Costs: 81 KB CSS + 56 KB JS per page (uncompressed), `dashboard.css` injected in the body, sparkline requests per visible card, SSE per tab. No critical-CSS split, no font preload (nothing to preload yet).

## 8. Constraints for the redesign (summary)

* Keep every route, controller, POST contract, permission check, setting switch and translation key; new strings go to `resources/lang/de/<area>.php` and must pass `TranslationCoverageTest`.
* Keep the DOM contracts in §2.6 or migrate module + test + template in one commit.
* No inline styles/scripts (CSP), no CDN, no new Composer/npm dependencies; icons, fonts and components must be shipped in the repository.
* Query budgets (`QueryCountTest`) and the existing feature tests (`tests/Feature/Shell/*`, `tests/Feature/Dashboard/*`, `CustomerPanelTest`, …) must stay green on PHP 8.3 and 8.4; PHPStan clean.
* The admin layout shares `app.css`, `shell.css`, the palette, bell, toasts and motion with the customer layout – token and component changes affect the administration and must be checked there as well (the brief scopes the redesign to the customer panel; the admin must not regress).
