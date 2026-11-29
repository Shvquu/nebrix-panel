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

* `service.labels_updated` (customer or team member)

## Scheduler tasks / mail templates

* none

## Tested only against fakes

* Mini graphs: Proxmox `rrddata` (FakeProxmox), Pterodactyl Client API
  `resources` and Application API `servers/{id}?include=allocations` (FakeHttp).

## Limitations

* The operating system marks are simplified shapes, not the official logos.
