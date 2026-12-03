# Customer dashboard and service list

This document describes the customer start page (`/dashboard`), the service
list (`/services`) and the invoice overview (`/invoices`) features of the
dashboard area. Code: `src/Dashboard/`, `src/Controller/Customer/DashboardController.php`,
`ServiceCardController.php` (mini graphs, labels) and `BulkController.php` in
`src/Controller/Customer/`, the hooks in `ServiceController::index()` and
`InvoiceController::index()`, routes `config/routes/dashboard.php`, settings
`config/settings/dashboard.php`, templates `resources/views/customer/dashboard.twig`
(+ widgets in `customer/dashboard/`), `resources/views/customer/services/index.twig`
(+ `_card.twig`, `_table.twig`, `_menu.twig` – the row action menu of cards and
table rows –, `_macros.twig`, `_label_dialog.twig`, `_bulk_results.twig`),
`resources/views/customer/invoices/index.twig` (+ `_spending.twig`),
assets `public/assets/css/dashboard.css` and `public/assets/js/dashboard/*.js`
(`cards.js`, `sparklines.js`, `labels.js`, `layout.js`, `bulk.js`, `popover.js`;
loaded by these pages only, no inline code, no libraries), German texts
`resources/lang/de/dashboard.php`, tests `tests/Feature/Dashboard/`. The pages are
built from the shared components of `public/assets/css/ui.css` (`.ui-card`,
`.ui-badge`, `.ui-table`, `.ui-tabs`, `.ui-filters`, `ui.menu`, `ui.page_header`,
`ui.breadcrumbs`, the empty state of `macros/empty.twig`); `dashboard.css` only
holds what is specific to these pages.

## Service cards

The service list and the "Services" section of the dashboard show one card per
service (`Nebrix\Dashboard\ServiceCards`). All values come from the database –
rendering the list never contacts a remote system.

| Kind | Picture | Facts with copy button |
|---|---|---|
| Game server | cover image of the game (`/media/games/{image}`, active games only) | address `IP:Port` (primary allocation stored with the service) |
| VPS / LXC / dedicated | operating system logo (simplified monochrome inline SVG) | IPv4, IPv6, hostname, SSH command (`ssh <user>@<IPv4>`; not for Windows) |
| TeamSpeak | category icon | `voice host:port` |
| Domain | category icon | domain name, expiry date (end of the paid term or the scheduled cancellation date) with "in N days" (highlighted from 30 days) |

* **Operating system**: detected (`Nebrix\Dashboard\OsLogo`) from the name of the
  server template of the service (`remote.template_id`), the label of the image in
  the product's reinstall list, the image (`remote.template`) or the LXC
  `ostemplate`. Known: Debian, Ubuntu, Rocky Linux, AlmaLinux, CentOS, Fedora,
  openSUSE, Arch Linux, Alpine Linux, FreeBSD, Windows; others get a generic
  server icon. The marks are simplified shapes, not the official logos.
* **SSH user**: the cloud-init user of the KVM template, otherwise `root`.
* Addresses are only shown while the service is active or suspended.
* Every card shows status, next due date and the net recurring price.
* **Copy buttons** use the Clipboard API (fallback: a temporary text field and
  `execCommand('copy')`); success is shown with a check mark and announced in a
  `role="status"` live region; failures tell the customer to copy manually.
* **Row action menu** (`_menu.twig`, `ui.menu`): Manage, Open console and Show
  access data (each only with the matching permission) and Add/Edit label (owner or
  `services.manage`); the same menu on the card and in the table row.
* **Card/table toggle** on the service list: the choice is remembered per browser
  in `localStorage` (`nx.services.view`, wrapped in `try/catch` – without storage
  the list simply starts with the cards). Without JavaScript the cards are shown
  and the toggle is hidden. The table is a `.ui-table`: the type, next due date
  (`data-priority="2"`) and address, price (`data-priority="3"`) columns leave
  below 1024 / 768 px, service, status and the menu always stay.
* Services shared through team access are listed under "Shared with me" with the
  owner's name, with the same cards.
* **Service list page** (`/services`): breadcrumbs (Dashboard › My services), page
  header with the number of services, filter bar (search, category, tag; see
  below), **status chips** (All, Active, Suspended, Pending, Ended – links with the
  number of matching services, `aria-current` on the chosen one), the bulk bar and
  the cards/table. Empty states: "You have no services yet" with a link to the
  store, "No services match your search" with "Reset filter".

## Mini graphs (sparklines)

Cards of active VPS/LXC servers and game servers show CPU and memory of the last
hour as two small SVG lines (`public/assets/js/dashboard/sparklines.js`, no chart
library). The data is loaded per card when it scrolls into view
(IntersectionObserver; without it all cards load at once) from
`GET /services/{id}/sparkline.json`:

```json
{"points": 20, "cpu": [12.0, …], "mem": [25.0, …], "cpu_now": 68.0, "mem_now": 25.0, "address": null}
```

* **Servers** (`Nebrix\Dashboard\Sparklines`): the resource graph data of the
  last hour (`ResourceGraphs`, cached per server for `server.graph_cache_seconds`,
  guest marker checked before every Proxmox request) reduced to 20 averages; memory
  as a share of the maximum.
* **Game servers**: Pterodactyl keeps no history. The panel reads the live values
  (Client API) at most every 3 minutes per server while a card is viewed and keeps
  the samples of the last hour encrypted in `nx_cache` (`dash-samples:<id>`), so a
  new server shows "Values are being collected …" at first. CPU is shown as a share
  of the server's CPU limit.
* **Game server address**: the first request also reads the primary allocation
  (Application API, `include=allocations`) and stores `address` (`alias` or IP,
  `:port`) and `address_at` in the service's remote state; it is refreshed at most
  once a day and only stored when the server still carries the service's
  identifier. From then on the card renders the address server-side.
* Summaries are cached for 60 seconds per service (`dash-sparkline:<id>`).
* **Access**: own services and services shared with the team permission
  `services.view` (like the resource graphs); everything else answers 404. Only
  active services; setting off → 404 and no graphs on the cards.
* **Rate limit**: 240 requests per user and 5 minutes (429).
* Failures of Proxmox/Pterodactyl answer 502 (`unavailable`, logged as notice);
  the card then says "Live values are currently unavailable.".
* Accessibility: each graph is an `role="img"` SVG whose label states the current
  and the maximum value; the current values are also printed as text.

Setting (Admin → Settings → System → Customer dashboard):
`dashboard.sparklines` (default on).

## Nicknames, colors and tags

Customers label their services (`Nebrix\Dashboard\ServiceLabels`, table
`nx_service_labels`, one row per service): a **nickname** shown instead of the
product name (the product name stays visible below it), a **color** from a fixed
palette (red, orange, yellow, green, teal, blue, indigo, purple, pink, gray – a
colored top edge on the card, a dot in the table) and up to **5 tags**.

* Edited in a dialog (`<dialog>`, opened by the tag button of a card,
  `public/assets/js/dashboard/labels.js`; Escape and the backdrop close it, focus
  returns to the button) that posts `POST /services/{id}/labels`
  (`nickname`, `color`, `tags` comma-separated or as list, `return_to` =
  `/services` or `/dashboard`). Without JavaScript the button stays hidden.
* **Who may change labels**: the owner and team members with the permission
  `services.manage` for that service. Members with `services.view` only see the
  labels (POST → 403, no edit button); everybody else gets 404. The customer
  group's "manage services" switch does not apply – labels do not change the
  service. The labels belong to the service, so owner and team see the same ones;
  `updated_by` records who changed them last; every change is audit-logged
  (`service.labels_updated`, only whether a nickname is set, the color and the
  number of tags).
* **Validation**: nickname ≤ 60 characters, tags ≤ 24 characters each and only
  letters, digits, spaces and `- _ . # +`; control, format and bidi characters are
  removed and whitespace is collapsed; duplicate tags (case-insensitive) are
  dropped; colors only from the palette. Errors are shown as a message, nothing is
  stored. All values are escaped by Twig (also in `data-*` attributes).
* **Rate limit**: 60 changes per user and 10 minutes.
* **Search, tag, category and status filter** on the service list
  (`GET /services?q=…&tag=…&category=…&status=…`, server-side, works without
  JavaScript, `ServiceCards::listing()`): the search covers name, nickname, game,
  operating system, tags, addresses, domain, owner of shared services and the
  number (`#12`); tags match case-insensitively; `category` is a key of
  `ServiceCategories::TILES` (`dedicated`, `vps`, `gameserver`, `webhosting`,
  `domain`, `teamspeak`, `more` – the dashboard category tiles link here);
  `status` is `active`, `suspended`, `pending` (pending, provisioning, failed) or
  `cancelled` (cancelled, terminated – `ServiceCards::STATUS_FILTERS`). Unknown
  values are ignored. The category select lists only categories with services and
  their count; the status chips count within the current search, tag and
  category. All filters work on the loaded cards – no extra statement. While
  typing, the list is filtered instantly in the browser as well; the number of
  shown services is announced to screen readers.

## Customizable dashboard

The start page (`/dashboard`) shows the status notices, the unpaid-invoice notice
and the **welcome strip** at the top (`_welcome.twig`: greeting by the shop's local
time, customer number with copy button, account status badge, registration date,
wallet balance, support PIN in a popover – `popover.js`, a `<details>` element
closed by Escape and outside clicks – and the icon actions), then the **widgets**
in the customer's order (`Nebrix\Dashboard\DashboardLayout`, data in
`Nebrix\Dashboard\DashboardWidgets`, partials in `resources/views/customer/dashboard/`):

| Widget | Content | Offered when |
|---|---|---|
| `onboarding` – Getting started | onboarding checklist (below) | after the first order, until complete or dismissed |
| `kpis` – At a glance | KPI cards: active services (own + shared with `services.view`), wallet balance (with the spending of the last 30 days against the 30 days before – only when paid invoices of at least two months exist and one of them is older than both periods; drawn in a neutral colour, spending less is no success), open invoices (count, open total, overdue) and open tickets; each links to its page; count-up with JavaScript | always (tickets card only with the ticket module) |
| `actions` – Quick actions | Order a server / webhosting / a domain (when orderable products exist and the customer group may order), Open support ticket, Add wallet credit (credit payments enabled) | always (compact empty state when nothing is available) |
| `categories` – Service categories | one tile per portal category (`Nebrix\Dashboard\ServiceCategories::TILES`) with the number of active products (own + shared, counted from the loaded services), link to `/services?category=<key>` and to the store; tiles without products and without anything to order are left out | always |
| `services` – My services | the first six service cards (own first, then shared), link "Show all N services" | always |
| `finance` – Finances | wallet balance, automatic payment setting, monthly costs and product count; segmented tabs: open invoices (up to 5, "Pay now"), upcoming payments (below), latest transactions | always |
| `activity` – Recent activity | the last 10 events of the account (`Nebrix\Dashboard\ActivityFeed`, below) | always |
| `tickets` – Support tickets | open tickets (latest 4), "Open support ticket" when none | tickets enabled |
| `status` – System status | overall state, one line per component group (worst state, "N of M operational"; hidden components are never named), next planned maintenance, latest 3 blog posts (blog enabled) | always |
| `community` – Discord community | link/unlink, invite | Discord configured or linked |

Widget IDs of earlier versions in stored layouts map onto their successors
(`DashboardLayout::ALIASES`: `invoices`, `payments`, `credit` → `finance`, `news` →
`status`, `figures` dropped); a merged widget is hidden only when every
predecessor was hidden. The preferences row (`layout`,
`onboarding_dismissed_at`) is read once per request (`DashboardLayout::preferences()`).
All values are real values of the account – the dashboard never shows invented
numbers or trends.

* **Customize**: the "Customize" button opens a panel listing all offered widgets
  with a checkbox (shown/hidden), a drag handle (drag and drop) and up/down
  buttons (keyboard alternative; the new position is announced in a live region;
  Escape closes the panel). "Save dashboard" posts `POST /dashboard/layout`
  (`order[]`, `visible[]`); "Restore default" posts `POST /dashboard/layout/reset`.
  Without JavaScript the panel opens via `/dashboard?customize=1` and every up/down
  button submits the form (`move=<widget>:up|down`), so the order can be changed
  with plain form posts.
* **Storage**: per user in `nx_dashboard_preferences` (`layout` JSON with `order`
  and `hidden`); no row = default layout (the order of the table above, all
  shown). Unknown IDs are dropped. Widgets added in later versions appear after the
  widget that precedes them in the default order. Widgets that are not offered at
  the moment (e.g. tickets switched off) keep their stored state.
* Only the visible widgets load their data; every query is scoped to the signed-in
  user (team members see their own dashboard).
* Rate limit: 60 layout changes per user and 10 minutes.

## Onboarding checklist

After the first order (an order or an own service exists) the dashboard shows
"Getting started" (`Nebrix\Dashboard\Onboarding`) with a progress bar (`<progress>`)
and these steps, each linking to the page where it is done. Completion is detected
from the account on every page view:

| Step | Shown | Done when |
|---|---|---|
| Your service is ready → `/services` | always | an own service is active |
| Add an SSH key → `/account/ssh-keys` | the customer has a VPS/LXC server | an SSH key is stored |
| Enable two-factor authentication → `/account/two-factor/setup` | always | 2FA is on |
| Save a payment method → `/account/payment-methods` | saved payment methods are offered (Stripe enabled + `payments.stripe.saved_methods`) | an active saved method exists |
| Choose your notifications → `/account/notifications` | always | the notification settings were saved once |

* When every step is done the checklist disappears.
* "Hide checklist" (`POST /dashboard/onboarding/dismiss`) hides it for good
  (`nx_dashboard_preferences.onboarding_dismissed_at`); restoring the default
  layout keeps it dismissed. Like every widget it can also be hidden or moved in the
  customize panel.
* Team members only see a checklist for their own account (after their own first
  order).

## Activity feed

`Nebrix\Dashboard\ActivityFeed::forUser()` returns the last 10 events of the
account from the tables that already record them – orders, invoices created and
paid, renewal invoices, refunds and payments without an invoice (completed
transactions), services activated / suspended / terminated, orders cancelled
(a service that ended in status `cancelled`, for example after a refund),
cancellations the customer sent in (`nx_cancellations`, withdrawals left out), package
upgrades and downgrades, staff replies on tickets and closed tickets, credit added
and used (credit ledger), accepted team invitations. One `UNION ALL` statement
whose every branch is scoped to the user and limited on its own; the outer query
orders by time. Each event has a translated title, an icon with a tone, the amount
where there is one, the relative time (`<time datetime>` with the absolute
timestamp) and a link to the order, invoice, transaction list, service, ticket,
wallet or team page. Payments of invoices appear as "Invoice paid" (not twice).

The stored suspension reason of a service is **never printed**: it can hold an
internal note of the staff. Only the scheduler's reason `overdue` is explained,
with the fixed sentence `ActivityFeed::NOTE_OVERDUE`.

## Upcoming payments and spending chart

**Upcoming payments** (`Nebrix\Dashboard\UpcomingPayments`, dashboard widget) lists up
to 8 entries in date order:

* every **open invoice** of the customer (overdue ones marked), and
* **renewals** of active/suspended services due within `dashboard.upcoming_days`
  (default 45, 7–120) that have no open renewal invoice yet and no scheduled
  cancellation. Their amount is **estimated** like the renewal invoice: price of
  the next term (`next_recurring_amount`, else the current one) plus the booked
  add-ons, VAT by the customer's current tax treatment (marked with `*`).

For each entry the widget says who pays it, with the conditions of the automatic
payments: **"Paid from credit"** for renewal invoices/renewals when automatic
payment from credit is on (setting `billing.auto_pay_credit`, credit payments
enabled, the customer's own switch) and the balance covers it – the balance is
used up in date order; otherwise **"Charged to <method>"** when saved payment
methods are offered, the customer switched automatic payment on and has a default
method (cards from 0.50, SEPA only in EUR); otherwise "Payment by you" / "Overdue".
Order and add-on invoices are never paid automatically. Services show the
customer's nickname.

**Spending chart** (`Nebrix\Dashboard\SpendingChart`, invoice overview `/invoices`):
paid invoices of the last 12 months (gross, by month of payment in the configured
time zone, in the shop currency) as server-rendered SVG bars (no inline styles;
each bar has a `<title>`), summarized in the caption (`role="img"`,
`aria-labelledby`) and available as a table ("Show as table"). Credit top-ups are
not counted (invoices paid with that credit are), refunded invoices neither;
invoices in other currencies are left out with a note. Only the customer's own
invoices (team members see their own account's spending).

## Bulk actions

**Services** (`POST /services/bulk`, `services[]`, `action` = `start` | `stop` |
`restart`): cards and table rows of active services with a provisioner get a
checkbox when the user may manage them (owner, or team members with
`services.manage`). `Nebrix\Dashboard\BulkActions` handles every selected service
on its own, with the rules of the single action on the service page:

1. access through `TeamService` with `services.manage` (others: "not found or no
   permission"),
2. the "manage services" switch of the owner's customer group (also for members),
3. active service with a provisioner,
4. the provisioner's own action: start → `start`; stop → `shutdown` (graceful) or
   `stop` where that is not destructive (Pterodactyl, TeamSpeak); restart →
   `restart`/`reboot`. Destructive actions (Proxmox "Force stop", kill, reset),
   actions with input and queued actions are never used,
5. the per-service rate limit of the service page (`service-action:<id>`, 10 per
   5 minutes),
6. `ServiceActionRunner::run()` (audit log `service.action` per service).

**Invoices** (`POST /invoices/bulk-pay`, `invoices[]`): the overview's own unpaid
invoices get a checkbox while credit payments are enabled (not top-ups and gift
cards). Each invoice is looked up with `findForUser` (own invoices only – team
members never pay another account's invoices with their own credit, like the
single payment) and paid through the regular **credit gateway**
(`GatewayRegistry::availableFor(...)['credit']` → `CreditGateway::start()`: invoice
row lock, balance check and payment record in its own transaction), oldest due
date first, with a fresh balance for every invoice. No external payment flow.

Common rules: at most 25 items per request; unknown or invalid IDs are reported
as skipped; one failing item never stops the others. The redirect shows a summary
message (all / partly / nothing carried out) and the result of every item
(done / skipped / failed with the reason; the result list receives focus). Limits:
10 service bulk requests per user and 5 minutes; invoice bulk payments count as one
attempt of the existing payment limit (`payment-start:<user>`, 20 per hour). With
JavaScript (`public/assets/js/dashboard/bulk.js`): "select all", the number of
selected items, the selected total and a warning when the credit does not cover
it, confirmation for stop/restart/payment, card and table checkboxes in sync
(only the visible view submits). Without JavaScript the forms work as plain posts.
