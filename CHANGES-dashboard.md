# Changes: customer dashboard area

To be merged into CHANGELOG / ADMIN_GUIDE / DATABASE by the lead (then delete this file).
Details: `DOCUMENTATION/DASHBOARD.md`.

## User-visible changes

* **Visual service cards** on the service list and the dashboard: game cover and
  game name, operating system logo of servers, status, addresses (IPv4/IPv6,
  hostname, `IP:Port`, TeamSpeak address) and the SSH command with copy buttons,
  domain expiry, next due date and price. Card/table toggle on the service list
  (remembered per browser).
* **Mini graphs** (CPU/RAM of the last hour) on the cards of VPS/LXC and game
  servers, loaded lazily per visible card. Game servers: the primary allocation
  (`IP:Port`) is read once a day and stored with the service.
* **Nicknames, colors and tags** for services (owner and team members with
  `services.manage`), search and tag filter on the service list.
* **Customizable dashboard**: widgets (services, open invoices, credit balance, key
  figures, tickets, news and system status, Discord) can be shown/hidden and
  reordered (drag and drop or up/down buttons, also without JavaScript); stored
  per user.
* **Onboarding checklist** after the first order (service ready, SSH key for
  servers, 2FA, saved payment method if offered, notification settings) with
  progress bar, automatic completion and "Hide checklist".
* **Upcoming payments** widget (open invoices and estimated renewals of the next
  45 days with "Paid from credit" / "Charged to <saved method>" / "Payment by
  you") and a **monthly spending chart** (last 12 months, SVG bars + table) on the
  invoice overview.
* **Bulk actions**: start / stop / restart several services (each checked
  individually: team permission, customer group, state, per-service rate limit,
  existing action runner) and pay several own open invoices with account credit
  (each through the credit gateway in its own transaction); per-item results.

## Migrations, tables, columns

* `2026_11_30_000110_create_service_labels`: `nx_service_labels` (service_id PK → `nx_services`
  ON DELETE CASCADE, nickname, color, tags JSON, updated_by → `nx_users` SET NULL, timestamps)
* `2026_11_30_000111_create_dashboard_preferences`: `nx_dashboard_preferences` (user_id PK →
  `nx_users` ON DELETE CASCADE, layout JSON, timestamps)
* `2026_11_30_000112_add_onboarding_dismissal`: `nx_dashboard_preferences.onboarding_dismissed_at`
* Game servers: new keys `address`, `address_at` in `nx_services.remote`;
  cache keys `dash-sparkline:<id>`, `dash-samples:<id>` in `nx_cache`

## Settings

* `dashboard.sparklines` (bool, default on) – new group `dashboard`
  ("Customer dashboard") on Admin → Settings → System
* `dashboard.upcoming_days` (int 7–120, default 45)

## Permissions

* none (customer features; team access rules of `TeamService` apply)

## Routes

* `GET /services/{id}/sparkline.json` (`config/routes/dashboard.php`; `auth`, `verified`)
* `POST /services/{id}/labels`
* `POST /services/bulk`, `POST /invoices/bulk-pay`
* `POST /dashboard/layout`, `POST /dashboard/layout/reset`
* `POST /dashboard/onboarding/dismiss`
* `GET /dashboard?customize=1` opens the layout panel
* `GET /services` renders the new cards (query `q`, `tag`)

## Audit log

* `service.labels_updated` (customer or team member); bulk service actions are
  logged per service by the existing `ServiceActionRunner` (`service.action`)

## Security notes (for SECURITY.md)

* Every new endpoint looks services up through `TeamService` (own or shared with
  the needed permission; others 404) and invoices with `findForUser` (own only).
* Mini graphs: `services.view`; labels: owner or `services.manage` (view-only
  members 403); bulk service actions: `services.manage` + the owner's customer
  group switch + the per-service action limit + the existing action runner;
  bulk credit payment: own invoices only, regular credit gateway per invoice.
* Rate limits: mini graphs 240/5 min, label changes 60/10 min, layout changes
  60/10 min, service bulk requests 10/5 min per user; invoice bulk payment counts
  against the existing `payment-start` limit.
* Labels are normalized (control/format/bidi characters removed, lengths limited,
  tag character whitelist, color palette whitelist) and escaped by Twig.
* No inline scripts/styles: charts are server-rendered SVG attributes or SVG
  paths built with DOM APIs; texts for JavaScript come from `data-*` attributes.

## Shared files touched (small hunks)

* `src/Controller/Customer/ServiceController.php` – `index()` renders the cards
  (`ServiceCards::listing()`) and the bulk results
* `src/Controller/Customer/InvoiceController.php` – `index()` adds the spending
  chart and the bulk payment results
* `src/Controller/Admin/SettingsController.php` – settings group `dashboard` on the
  "System" page
* `src/Controller/Customer/DashboardController.php` – rewritten for the widgets
  (support PIN action unchanged)

## Scheduler tasks / mail templates

* none

## Tested only against fakes

* Mini graphs: Proxmox `rrddata` (FakeProxmox), Pterodactyl Client API
  `resources` and Application API `servers/{id}?include=allocations` (FakeHttp).

## Limitations

* The operating system marks are simplified shapes, not the official logos.
* Game server mini graphs only exist while customers look at their cards
  (Pterodactyl keeps no history): the first view shows "Values are being
  collected …". Servers need the Proxmox graph data (`rrddata`).
* The game server address is read from Pterodactyl when a card loads its mini
  graph (at most once a day); before that the card shows no address.
* Renewal amounts in the payments timeline are estimates (the renewal invoice can
  differ, e.g. after a tax change or an ended bundle discount); they are marked.
* Bulk actions and the spending chart only use the shop currency for credit and
  sums; invoices in other currencies are not paid with credit (as before) and are
  left out of the chart.
* The card/table choice is stored per browser (`localStorage`), the dashboard
  layout per user (server).
