# Changes: customer dashboard area

To be merged into CHANGELOG / ADMIN_GUIDE / DATABASE by the lead (then delete this file).
Details: `DOCUMENTATION/DASHBOARD.md`.

## User-visible changes

* **Visual service cards** on the service list and the dashboard: game cover and
  game name, operating system logo of servers, status, addresses (IPv4/IPv6,
  hostname, `IP:Port`, TeamSpeak address) and the SSH command with copy buttons,
  domain expiry, next due date and price. Card/table toggle on the service list
  (remembered per browser).

## Migrations, tables, columns

* none so far

## Settings

* none so far

## Permissions

* none (customer features; team access rules of `TeamService` apply)

## Routes

* none so far (`GET /services` renders the new cards)

## Scheduler tasks / mail templates

* none

## Tested only against fakes

* –

## Limitations

* The operating system marks are simplified shapes, not the official logos.
