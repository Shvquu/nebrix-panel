# Interface frame (customer and admin areas)

This document describes the parts of the interface that are shared by every page of the customer area (`layouts/customer.twig`) and the administration (`layouts/admin.twig`): the command palette, navigation enhancements, toasts, the notification center, the mobile bottom navigation, micro-animations and empty states.

Everything is server-rendered; the JavaScript in `public/assets/js/shell/` only enhances the pages (no framework, no CDN, no inline scripts or styles – the strict Content Security Policy stays unchanged unless noted). All features respect `prefers-reduced-motion`, keep the keyboard focus visible and work without JavaScript in a reduced form.

## Command palette (Ctrl+K / Cmd+K)

Opens with **Ctrl+K** (Windows/Linux) or **Cmd+K** (macOS), with **/** when no input field has the focus, by clicking or typing into the search field of the top bar, or with the search button (staff without the customer search). One field searches:

| Area | Source | Groups |
|---|---|---|
| Both | side menu (rendered by the server, so only permitted entries) | Pages |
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

The list pages `/notifications` (customer area) and `/admin/notifications` (administration) show all entries with pagination (30 per page); opening an entry is a form button (`POST …/{id}/open` marks it as read and redirects to its link), each unread entry has **Mark as read**. The menu entry **Notifications** of the customer area now opens the notification center; its page links to the e-mail settings (`/account/notifications`), which are also a command in the palette.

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

**Menu** opens the existing side menu as a sheet from the bottom (`public/assets/js/shell/mobile.js`): the sheet is a modal dialog while open (the page behind is `inert`, the focus moves to the current menu entry and stays inside), Escape, the backdrop or **Menu** close it and return the focus. Without JavaScript **Menu** is an anchor to the side menu, which CSS shows with `:target` (the browser's back button closes it again). On these screens the top bar drops the menu button and the dark-mode toggle (dark mode stays in the command palette); the page content gets extra space at the bottom and toasts appear above the bar. The administration keeps its top bar and side menu; there, the status page and customer area icons are hidden below 600 px.

## Micro-animations and reduced motion

All motion uses `transform`, `opacity`, colours or shadows – never properties that move other content – and is switched off with `prefers-reduced-motion: reduce` (CSS media queries in `shell.css`, a `matchMedia` check in `motion.js`).

| Element | Behaviour |
|---|---|
| Buttons, icon buttons, chips, tabs | colour/shadow transitions on hover; pressed state `scale(.96)` |
| Cards that are links (`a.card`, `a.p-card`, `a.p-stat`) | lift by 2 px with a stronger shadow on hover, settle on press |
| KPI values with `data-count-to` | count up from 0 when they come into view (750 ms, ease-out). The server renders the final value; the script only animates the number inside it (prefix/suffix such as "€" stay, `data-count-decimals` for decimals), keeps the width (`tabular-nums`, fixed minimum width) and gives screen readers the final value only. Values with child elements, unknown formats or 0 are left as they are. Used on the admin dashboard; other pages (e.g. the customer dashboard) can add `data-count-to="{{ value }}"` to their KPI elements. |
| Status badges | the `status_class` filter adds `badge-live` for `active`, `running` and `online`: a dot in front of the text that pulses softly (static with reduced motion) |
| `<details>` | opens and closes smoothly in browsers that support `::details-content` (others open instantly) |
| Focus | buttons, icon buttons, chips, tabs and menu entries have a visible 2 px focus outline for keyboard users |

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
