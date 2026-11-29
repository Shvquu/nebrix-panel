# Changes: interface frame (shell)

Details: [DOCUMENTATION/INTERFACE.md](DOCUMENTATION/INTERFACE.md).

## User-visible changes

* **Command palette** (Ctrl+K / Cmd+K, "/", or the search field in the top bar) in the customer and admin areas: menu pages, commands (new ticket, top up credit, restart server → service page actions, pay invoices, order, change password, dark mode; staff: create customer/product, customer area, status page) and server-side search (customers: own and team-shared services, domains, invoices, tickets, orders; staff: customers, services, domains, invoices, orders, tickets – per permission). Keyboard navigation, grouped results, recently opened items, skeleton placeholders while loading.

## Migrations, tables, columns

* `2026_11_30_000100_add_search_indexes`: indexes `idx_nx_users_last_name`, `idx_nx_users_first_name`, `idx_nx_users_company`, `idx_nx_services_name`, `idx_nx_services_search_host`, `idx_nx_ip_addresses_address`, `idx_nx_tickets_subject`; virtual generated column `nx_services.search_host` (host name/domain from `config._options`, search only).

## Routes

* `GET /search` (auth, verified) – palette search of the customer area (`?pick=servers` lists servers for "Restart server").
* `GET /admin/search` (auth, staff) – palette search of the administration.

## Settings, permissions, scheduler tasks, mail templates

* None so far (search groups use the existing permissions).

## Shared files touched

* `resources/views/layouts/base.twig` (`shell.css`, block `head_extra`), `layouts/customer.twig`, `layouts/admin.twig` (palette trigger, palette partial, scripts).

## Tested only against fakes

* Nothing external.

## Limitations

* Staff search uses prefix matches (a word in the middle of a name is not found); customers' search matches anywhere within their own rows.
* "Recently opened" is stored per browser (localStorage) and cleared on sign-out through the menu, not when a session simply expires.
