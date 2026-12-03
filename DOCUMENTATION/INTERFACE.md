# Interface frame (customer and admin areas)

This document describes the parts of the interface that are shared by every page of the customer area (`layouts/customer.twig`) and the administration (`layouts/admin.twig`): the application shell (tokens, sidebar, top bar, menus), the command palette, navigation enhancements, toasts, the notification center, the mobile bottom navigation, micro-animations and empty states.

Everything is server-rendered; the JavaScript in `public/assets/js/shell/` only enhances the pages (no framework, no CDN, no inline scripts or styles – the strict Content Security Policy stays unchanged unless noted). All features respect `prefers-reduced-motion`, keep the keyboard focus visible and work without JavaScript in a reduced form.

## Application shell (redesign phases 2 and 3)

Both panels render the same shell from `layouts/customer.twig` and `layouts/admin.twig` (DOCUMENTATION/COMPONENT_ARCHITECTURE.md): a skip link (`<a class="ui-skip" href="#main">`), the sidebar partial, a main column with the top bar partial and `<main class="ui-content p-content" id="main" tabindex="-1">` (toasts, optional breadcrumbs, `block page_header`, `block content`), the bottom navigation (customer area), the command palette and one set of icon `<template data-icon="…">`s (`partials/ui/icon_templates.twig`) that the palette and the bell clone for their rows. Page stylesheets go into `{% block styles %}` (rendered in `<head>`), not into `block content`.

### Design tokens, Inter and icons

`public/assets/css/ui.css` is loaded before `app.css`. It declares the `--ui-*` tokens (colours of the brief with the dark palette as primary design and a derived light theme, spacing, type, radius, shadow, z-index, motion and layout scales), the Inter `@font-face` (`public/assets/fonts/critical/InterVariable.woff2`, preloaded), the base typography and the component library (`.ui-btn`, `.ui-iconbtn`, `.ui-badge[data-tone]`, `.ui-card`, `.ui-kpi`, `.ui-page-header`, `.ui-crumbs`, `.ui-table`, form controls incl. `.ui-switch` / `.ui-radio-card` / `.ui-fieldset` / `.ui-filters`, `.ui-alert`, `.ui-tabs`, `.ui-pagination`, `.ui-menu`, `.ui-dialog`, `.ui-tooltip`). Legacy classes (`.btn`, `.badge`, `.card`, `.table`, `.alert`, `.p-icon-btn`, `.p-card`, …) are listed in the same rule blocks, so pages that still use them render the new look; `app.css` keeps the old variable names as aliases of the tokens. `tests/Unit/View/ThemeContrastTest.php` checks every token pair for WCAG AA in both themes.

Icons are the Lucide path data in `macros/icons.twig` (`i.icon(name, class)`, 24 × 24, stroke 1.75); the old names stay as aliases.

### Sidebar

`partials/ui/sidebar.twig` renders the groups of `customer_nav()` / `admin_nav()` (Twig functions of `ShellTwigExtension` backed by `src/Shell/CustomerNavigation.php` and `AdminNavigation.php`; every entry carries its condition, so the templates only loop). Customer groups: OVERVIEW (Dashboard), PRODUCTS (My services, Orders), FINANCES (Wallet → `/invoices#top-up` until the wallet page exists, Invoices, Transactions, Payment methods, Gift cards), SUPPORT (Support tickets, Help center, System status – help center and status page keep their public layouts), ACCOUNT (Profile, Settings `/account/settings`, Security, Team, Notifications, SSH keys, E-mail settings `/account/notifications`, Newsletter & reviews `/account/communication`, API access, Referral program, Partner program). The store groups ("Order now") are the **Order** menu of the top bar; "Administration" is in the profile menu of staff. `tests/Unit/Shell/CustomerNavigationTest.php` guards that every link of the former sidebar is still present.

The active entry has `aria-current="page"` and `.is-active` (the palette still collects pages from `.p-nav a[href]` and, for the Order menu, from `[data-palette-pages] a[href]`). The footer keeps the § 312k links. **Collapse menu** turns the sidebar into a 72 px icon rail (`html[data-sidebar="collapsed"]`, ≥ 1024 px) with tooltips on hover and focus (`public/assets/js/ui/tooltip.js`, one `role="tooltip"` element linked with `aria-describedby`). The state is stored in `localStorage` (`nx.sidebar`) and the cookie `nx_sidebar=collapsed`; `View::globals()` renders `data-sidebar` on `<html>` from the cookie and the tiny synchronous `public/assets/js/ui/boot.js` in `<head>` restores it from `localStorage` before the first paint, so the rail never flashes. Below 1024 px the sidebar is a left drawer: the menu button of the top bar and **Menu** of the bottom navigation open it (`shell/mobile.js`: `role="dialog"`, the main column is `inert`, focus moves to the current entry, Escape / backdrop / the buttons close it and return the focus); without JavaScript the bottom-navigation anchor shows it with `:target`.

### Top bar

`partials/ui/topbar.twig` (`area: customer | admin`): menu button, the search field (`[data-palette-trigger]`, product search / customer search without JavaScript), and the actions: **Order** menu (customer area, the store groups + "All products"), cart with the item count (`cart_count()`, one `COUNT(*)` per page, badge only when > 0), the notification bell, the **theme menu** (Light / Dark / Follow the device setting as `menuitemradio`; `ui/shell.js` writes the `nx_theme` cookie – "system" is stored as a choice of its own, so it wins over the operator's default theme – and `window.NebrixShell.toggleTheme()` serves the palette command) and the **profile menu** (name and e-mail, Profile, Security, Team, Administration for staff; admin: My security, Customer area; Sign out as a `POST /logout` form). Admin top bar: the search button for staff without `customers.view`, status page and customer area links (hidden below 600 px).

Menus are the `ui.menu` macro of `macros/ui.twig` with `public/assets/js/ui/menu.js`: `aria-haspopup="menu"` / `aria-expanded`, `role="menu"` panels, ArrowDown/ArrowUp open and focus the first/last entry, arrow keys, Home and End move, Escape closes and returns the focus, Tab, a click outside or the focus leaving close. A panel that a clipping ancestor (a card with `overflow: hidden`, a scrolling table wrapper) or the viewport would cut off is placed as a fixed panel (`data-menu-fixed`) at its button, above it when there is no room below, always between the top bar and the mobile bottom navigation; it closes when the page scrolls or resizes. Without JavaScript a menu opens on focus and **Sign out** is a plain button in the sidebar. `public/assets/css/noscript.css` (loaded in `<noscript>`) shows every tab panel of a button tab list (`[role="tablist"][data-ui-tabs]`) and hides the tab buttons. `ui.breadcrumbs(items)` (`<nav aria-label="Breadcrumb"><ol>` with `aria-current`, rendered by the layouts when a template sets `breadcrumbs`) and `ui.page_header({title, subtitle, badge}, actions)` are ready for the pages of phase 5.

## Command palette (Ctrl+K / Cmd+K)

Opens with **Ctrl+K** (Windows/Linux) or **Cmd+K** (macOS), with **/** when no input field has the focus, by clicking or typing into the search field of the top bar, or with the search button (staff without the customer search). One field searches:

| Area | Source | Groups |
|---|---|---|
| Both | side menu and the "Order" menu of the top bar (rendered by the server, so only permitted entries) | Pages |
| Customer | commands in `layouts/customer.twig` | New ticket (when tickets are enabled), Top up credit, Restart server, Pay open invoices, Order a new service, Change password, Toggle dark mode |
| Admin | commands in `layouts/admin.twig` | Create customer (`customers.manage`), Create product (`products.manage`), Open the customer area, Open the status page, Toggle dark mode |
| Customer | `GET /search?q=…` | Services, Domains, Invoices, Support tickets, Orders |
| Admin | `GET /admin/search?q=…` | Customers, Services, Domains, Invoices, Orders, Support tickets |

Keyboard: **↑/↓** move, **Enter** opens (Ctrl/Cmd+Enter in a new tab), **Esc** closes (in "choose a server" it first returns to the search). The palette is a modal `<dialog>` (focus stays inside, the background is inert), the field is an ARIA combobox with `aria-activedescendant`, results are a listbox with labelled groups, and the number of results is announced through a polite live region.

**Restart server** switches the palette to "choose a server": it lists the active servers (VPS, LXC, dedicated, game and TeamSpeak servers) the user may manage – own ones and those shared with the team permission *services.manage* – and opens the service page at `#service-actions`, where the management card is scrolled into view and its first action button gets the focus. The restart itself is still a normal POST with CSRF token and confirmation on the service page.

**Recently opened** lists the last six results the user opened (title, subtitle, link) in the browser's `localStorage`, under a key per user ID. It is cleared when the user signs out through the menu. Nothing of it is sent to the server.

Without JavaScript the top-bar field keeps working as before (product search in the customer area, customer search in the administration).

### Search endpoints

`GET /search` (signed-in, verified customers) and `GET /admin/search` (staff with `admin.access`) return JSON:

```json
{"query": "web", "groups": [{"key": "services", "label": "Dienste", "items": [{"title": "web-01", "subtitle": "VPS / KVM-Server · aktiv", "href": "/services/12", "icon": "services"}]}]}
```

* Queries shorter than two characters return no groups; longer ones are cut to 100 characters. The browser waits 180 ms after the last key press (debounce) and cancels outdated requests.
* At most 60 searches per user and minute (`429` with `Retry-After`), at most 8 results per group.
* Every result is authorised on the server:
  * **Customers** find their own services, domains (services of the category *domain*), invoices, tickets and orders, plus the services shared with them through team access with *services.view* (all or the selected services, active memberships of active accounts only – `TeamService::memberships()`) and the invoices of accounts that granted *billing*. Tickets and orders are never shared.
  * **Staff** only get the groups their role allows: customers (`customers.view`; customer accounts only, no staff accounts), services and domains (`services.view`), invoices (`invoices.view`), orders (`orders.view`), tickets (`tickets.view`). A role without any of these gets only the menu pages.
* Results contain plain text only and are rendered with `textContent`; links are always same-origin paths. Responses are `no-store`.
* Matching: customers – anywhere in service names, host names, IP addresses, invoice/order numbers and ticket subjects, within the account's own rows (small, index-scoped sets). Staff – **prefix** matches (`LIKE 'term%'`) on indexed columns, each as its own small lookup: e-mail, first name, last name, company, "first last" combinations, customer number (`123` or `#123`); service name, host name (`nx_services.search_host`), IP address (`nx_ip_addresses.address`), service ID; invoice and order numbers or IDs; ticket ID or subject.

Migration `2026_11_30_000100_add_search_indexes` adds the indexes `nx_users(last_name)`, `(first_name)`, `(company)`, `nx_services(name)`, `nx_ip_addresses(address)`, `nx_tickets(subject)` and the virtual generated column `nx_services.search_host` (host name or domain from the order options in `config._options`) with an index. The column is computed by the database, needs no backfill and is never written by the application.

## App-like navigation

### Prefetch on hover, focus and touch

`public/assets/js/shell/navigation.js` loads a page in the background when the pointer rests on a link for 80 ms, when a link gets the keyboard focus or when it is touched. It inserts a speculation rule (`<script type="speculationrules">` with a list rule, JSON only) per URL, so Chromium-based browsers keep the response in their prefetch cache and the following click shows the page immediately (also for our `Cache-Control: no-store` pages; the prefetch request carries `Sec-Purpose: prefetch`). Other browsers load pages normally.

Only pages that are safe to load without a click are prefetched (allow-list in `navigation.js`): the menu pages, invoice and ticket pages, account settings pages, help center pages, admin list pages and the admin detail pages of customers, invoices, orders, tickets, products and similar records. Never prefetched: other origins, links with `download`, `target`, `rel="nofollow"` or `data-no-prefetch`, sign-out, downloads and exports (PDF, XML, CSV, `export`, `download`), service pages (they ask the integrations for the live status), consoles, access data, two-factor setup, OAuth/payment returns, previews, confirmations and anything with a file extension. At most 25 prefetches per page; nothing on slow connections (2G) or with data saving.

Settings → System → Interface → **Load pages in advance** (`shell.prefetch`, default on) switches it off.

The Content Security Policy now ends `script-src` with `'inline-speculation-rules'`. This keyword allows only inline speculation rules (JSON, never executed) – not inline JavaScript; browsers that do not know it ignore it.

### View transitions

Same-origin page changes in the panels use cross-document view transitions (`@view-transition { navigation: auto; }` in `shell.css`): on wide screens the side menu and the top bar stay in place while the content cross-fades; on small screens the whole page cross-fades. Only with `prefers-reduced-motion: no-preference`; browsers without support navigate normally. A transition the browser skips has no effect on the navigation.

### Toasts

Flash messages of the customer and admin areas are rendered by the server as toasts in a fixed corner region (`partials/shell/toasts.twig`) instead of the box at the top of the page, so they never move the content. Success and info messages disappear after 6 / 8 seconds, warnings after 12 seconds, errors stay until they are closed. The timer pauses while the pointer or the keyboard focus is on a toast; Escape or the × button closes it. Messages are announced through polite (errors: assertive) live regions.

Without JavaScript the toasts are still shown; success and info messages hide themselves after 8 seconds (CSS), errors stay. The sign-in pages keep the classic message box above the form.

Other scripts can show a toast with `window.NebrixToast.show(type, text)` (`success`, `info`, `warning`, `error`; the text is set with `textContent`).

## Notification center (bell)

Both top bars have a bell with the number of unread entries (badge, "99+" above 99). Clicking it opens a dropdown with the eight latest entries (skeleton placeholders while they load); **Mark all as read** and **Show all notifications** lead on. Escape or a click outside closes it and returns the focus to the bell. Opening an entry marks it as read (`POST` with the CSRF token, `keepalive`) and follows its link. When the user returns to the tab, the badge is refreshed (at most once a minute). Without JavaScript the bell is a link to the list page.

The list pages `/notifications` (customer area) and `/admin/notifications` (administration) show all entries with pagination (30 per page); opening an entry is a form button (`POST …/{id}/open` marks it as read and redirects to its link), each unread entry has **Mark as read**. The menu entry **Notifications** of the customer area now opens the notification center; its page links to the e-mail settings (`/account/notifications`), which are also a command in the palette. Since phase 5.9 the list is the generic `.ui-list` component (`.ui-list__item[.is-unread]`, `__icon`, `__body`, `__title`, `__meta`, `__action`; the former `nx-notice*` classes remain as aliases on the same elements), the page header carries the unread count as a badge and the **Mark all as read** / **E-mail settings** actions, and in the customer area the page shows the breadcrumbs and the account sub-navigation.

### What creates entries

| Area | Event | Source |
|---|---|---|
| Customer | Invoice created, payment received, service ready, service suspended, ticket reply, ticket closed, maintenance announced, incident, order under review | the e-mail of the event: `NotificationRouter::route()` calls `InAppNotifications::fromMail()` for every queued e-mail of these templates |
| Customer | Team invitation accepted (to the account owner) | scheduler task `notifications.in_app` |
| Staff | Ticket assigned to me | the `ticket_assigned` e-mail (staff accounts only) |
| Staff | New ticket (`tickets.view`), order held for the fraud review (`orders.view`), add-on waiting for manual setup (`services.view`) | scheduler task `notifications.in_app`, to every active staff member with `admin.access` and the permission (super administrators always) |

The in-app entry is created **even if the customer switched the e-mail off** in the notification settings – the settings decide about e-mails and Discord messages only. Maintenance and incident entries are created when staff send the status e-mails to the affected customers (option on the status page), not for every status update.

Each recipient gets an event once: the e-mail's idempotency key, or a natural key (invoice number, order number, service link), or the record ID of the collected event is stored as a SHA-256 dedupe key (`UNIQUE (user_id, dedupe_key)`). The collector reads new tickets by ID and the other events by time (with a five-minute overlap) since its last run, using cursors in `nx_notification_cursors`; its first run only records the starting point, so no backlog is created. A failure to create an entry is logged and never breaks the action that caused it.

### Storage, language, retention

`nx_user_notifications` stores per recipient: `audience` (`customer` = customer area, `staff` = administration), `type`, `title_key` (the English source text, e.g. `New invoice :number`) and `params` (JSON placeholders), `link` (same-origin path only – links of e-mails to other hosts are dropped), `read_at`, `created_at`. The text is translated when it is shown, in the reader's current language; the German texts are in `resources/lang/de/shell.php`.

The scheduler task `notifications.in_app_prune` (daily) deletes entries older than **Settings → System → Interface → Keep in-app notifications for (days)** (`shell.notification_days`, default 90, 7–730).

### Endpoints

| Method | Path (customer / admin) | Purpose |
|---|---|---|
| GET | `/notifications`, `/admin/notifications` | list page |
| GET | `/notifications/feed`, `/admin/notifications/feed` | JSON `{unread, items: [{id, title, icon, href, read, time}]}` (plain text) |
| POST | `…/{id}/read` | mark as read (JSON with `Accept: application/json`, otherwise redirect) |
| POST | `…/{id}/open` | mark as read and redirect to the link |
| POST | `…/read-all` | mark all as read |

Customer routes need a signed-in, verified user; admin routes `admin.access`. Every query is scoped to the signed-in user **and** the area (`WHERE id = ? AND user_id = ? AND audience = ?`): IDs of other users or of the other area give 404. POST requests need the CSRF token (form field or `X-CSRF-Token` header).

## Mobile bottom navigation (customer area)

On screens up to 768 px the customer area shows a bar at the bottom with **Dashboard**, **Services**, **Invoices**, **Support** (tickets; the help center when tickets are switched off, else the status page) and **Menu** (`partials/shell/bottom_nav.twig`). Each target is at least 64 px high and a fifth of the width; the bar sits above the safe area of devices with a home indicator (`env(safe-area-inset-bottom)`, the viewport meta tag has `viewport-fit=cover`). The current area is marked with `aria-current="page"`.

**Menu** opens the side menu as a drawer from the left (`public/assets/js/shell/mobile.js`, see *Application shell*): the drawer is a modal dialog while open (the page behind is `inert`, the focus moves to the current menu entry and stays inside), Escape, the backdrop or **Menu** close it and return the focus. Without JavaScript **Menu** is an anchor to the side menu, which CSS shows with `:target` (the browser's back button closes it again). On these screens the top bar drops its menu button, below 640 px also the theme menu (the theme stays reachable through the command palette); the page content gets extra space at the bottom and toasts appear above the bar. The administration keeps its top bar and the drawer; there, the status page and customer area icons are hidden below 600 px.

## Micro-animations and reduced motion

All motion uses `transform`, `opacity`, colours or shadows – never properties that move other content – and is switched off with `prefers-reduced-motion: reduce` (CSS media queries in `shell.css`, a `matchMedia` check in `motion.js`).

| Element | Behaviour |
|---|---|
| Buttons, icon buttons, chips, tabs | colour/shadow transitions on hover; pressed state `scale(.96)` |
| Cards that are links (`a.card`, `a.p-card`, `a.p-stat`) | lift by 2 px with a stronger shadow on hover, settle on press |
| KPI values with `data-count-to` | count up from 0 when they come into view (750 ms, ease-out). The server renders the final value; the script only animates the number inside it (prefix/suffix such as "€" stay, `data-count-decimals` for decimals), keeps the width (`tabular-nums`, fixed minimum width) and gives screen readers the final value only. Values with child elements, unknown formats or 0 are left as they are. Used on the admin dashboard; other pages (e.g. the customer dashboard) can add `data-count-to="{{ value }}"` to their KPI elements. |
| Status badges | the `status_class` filter adds `badge-live` for `active`, `running` and `online`: a dot in front of the text that pulses softly (static with reduced motion) |
| `<details>` | opens and closes smoothly in browsers that support `::details-content` (others open instantly) |
| Focus | every focusable element has a visible 2 px focus outline (`:focus-visible` with `--ui-focus` in `ui.css`) for keyboard users |

## Account pages (redesign phase 5.8)

Every page under `/account/*` (and the notification center) renders breadcrumbs (Dashboard › Account › page), `ui.page_header` and the **account sub-navigation** `partials/ui/account_nav.twig`: a scrollable `ui-tabs` row built from the `account` group of `customer_nav()` (so the conditions of the sidebar – API, referral, partner, newsletter – apply here too) with the current page marked `aria-current="page"`. Styles live in `public/assets/css/account.css` (`{% block styles %}`), German texts in `resources/lang/de/account.php`. All server-side authorization, CSRF checks, re-authentication (password change, 2FA, API tokens) and the code paths of 2FA, sessions, API tokens, SSH keys and the team are unchanged – only templates were redesigned. `tests/Feature/Account/AccountPagesTest.php` guards the sign-in redirect, the sub-navigation with exactly one current entry, breadcrumbs and the absence of inline styles/scripts on all eleven pages.

| Page | What changed |
|---|---|
| Profile `/account/profile` | fieldsets *Personal data* (e-mail read-only with a hint to the security page), *Billing address*, *Business customers* (VAT status badge); aside with the customer number, member since, account status and links to the settings. Language and automatic payment moved to the settings page; `ProfileController::update()` ignores both fields when they are not sent (`AccountPreferences::languageRule(false)`). |
| **Settings** `/account/settings` (new) | `Customer\SettingsController` (`GET` show, `POST` update): language (same rule and update code as the profile via `Nebrix\Account\AccountPreferences`), theme preference (light / dark / follow the device – writes the `nx_theme` cookie server-side (`light`, `dark` or `system`), the same cookie the top-bar menu uses), automatic payment from credit (switch, same column as before), dashboard reset (`POST /dashboard/layout/reset` with confirmation), links to the e-mail settings, newsletter & reviews, notification center, profile and security. The page cannot change the e-mail address or the password. Audit action `account.settings_updated`. `CustomerNavigation` ACCOUNT › Settings leads here. Tests: `tests/Feature/Account/SettingsPageTest.php`. |
| Security `/account/security` | password card, 2FA card (steps when disabled; regenerate recovery codes and disable with a confirmation when enabled), sessions as a stacked table with a readable device summary – `Nebrix\Auth\UserAgentSummary::describe()` ("Chrome on Windows", "Safari on iPhone", "Automated client", "Unknown device"; `tests/Unit/Auth/UserAgentSummaryTest.php`) with the raw User-Agent in the `title` attribute – and "this device" badge, recent sign-ins. `/account/two-factor/setup` shows the steps, the QR code and the plain secret. |
| Team `/account/team` | members as cards (status, permission badges, service scope) with the edit form in a `<details>` disclosure and a confirmed **Remove**; memberships as a stacked table with **Leave**; invite form in the aside. |
| E-mail settings `/account/notifications` | one row per event (label, help, switches for e-mail and – when linked – Discord); mandatory e-mails as a disabled switch with "always sent". |
| Newsletter & reviews `/account/communication` | switches for the newsletter and review invitations (field names unchanged). |
| SSH keys `/account/ssh-keys` | stacked table (name + type, fingerprint, added, last used, confirmed delete); the add form in the aside, replaced by a notice at the limit. |
| API tokens `/account/api-tokens` | new-token card with the copy button (`data-copy="#new-api-token"`), stacked table (name with status badge and masked token, scope badges, last used, expires, confirmed revoke), create form in the aside (still asks for the password), **API documentation** header action. |
| Referral program `/account/referrals` | KPI cards (successful referrals, credit earned, personal link with copy button) instead of the `p-stats` cards, referrals table, "how it works" as numbered steps. |
| Partner program `/account/partner` | join card + steps before joining; afterwards KPI cards for the balances, partner link / statements / payout request (disabled with the reason), payout details form, commissions and payouts as stacked tables. |
| Team invitation `/team/invitations/{token}` | card listing the granted permissions and the service scope, **Accept invitation** / **Not now**. |

Shared additions for these pages: `macros/forms.twig` got `f.switch(name, label, checked, attrs)`, `f.radio_cards(name, label, options, selected, attrs)` and `f.fieldset(legend, body, help, attrs)`; the account & support block at the end of `ui.css` adds `.ui-tabs--scroll`, `.ui-list*`, `.ui-steps`, `.ui-linkcard*`, `.ui-meta`, `.ui-details`, the switch/radio-card refinements and `.ui-dialog--confirm`.

## Empty states and skeletons

`resources/views/macros/empty.twig` renders empty states with an inline SVG illustration (colours from CSS classes in `public/assets/css/empty-states.css`, no inline styles), an icon from `macros/icons.twig`, a title, an optional text and optional primary/secondary actions:

```twig
{% import 'macros/empty.twig' as nxe %}
{{ nxe.state({icon: 'cart', title: 'No orders yet.'|t, text: 'Your orders appear here after you have ordered a service.'|t, action: {label: 'Order now'|t, href: '/store'}}) }}
{{ nxe.row(5, {icon: 'cart', title: 'No orders.'|t}) }}   {# compact, as a table row over 5 columns #}
```

Texts are passed already translated (`|t`), so the translation coverage test finds them. The alias `nxe` avoids clashes with loop variables such as `e`.

Used on: orders, support tickets, transactions, SSH keys, team, API tokens, payment methods, gift cards, referrals and partner lists of the customer area, the notification center, the help center search (website layout) and the administration lists (customers, services, invoices, orders, tickets, transactions, payment events, products, coupons, sales, bundles, add-ons, add-on queue, fraud review, cancellations, customer groups, integrations, IP pools, server templates, jobs, audit log, login history, API tokens, canned responses, help center, status page, landing pages, blog, newsletter, subscribers, referrals, partners, gift cards, bank import, reseller tiers). Admin lists offer the "create" action only when the role may create (e.g. `products.manage` for coupons). The customer dashboard, service list and invoice list are left to their owners; they can use the same macro.

Content loaded by JavaScript shows skeleton placeholders (`.nx-skeleton*` in `shell.css`, shimmer off with reduced motion): the server results of the command palette and the notification dropdown.

### Transactions (customer area)

The menu entry **Transactions** of the customer area pointed to a page that did not exist (404). `GET /transactions` (signed-in, verified) now lists the account's own payments and refunds (date, payment method, invoice link, status, amount; refunds negative; 25 per page) – only rows of the signed-in account (`nx_transactions.user_id`).
