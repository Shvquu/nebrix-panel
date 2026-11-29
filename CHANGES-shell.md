# Changes: interface frame (shell)

Details: [DOCUMENTATION/INTERFACE.md](DOCUMENTATION/INTERFACE.md).

## User-visible changes

* **Command palette** (Ctrl+K / Cmd+K, "/", or the search field in the top bar) in the customer and admin areas: menu pages, commands (new ticket, top up credit, restart server → service page actions, pay invoices, order, change password, dark mode; staff: create customer/product, customer area, status page) and server-side search (customers: own and team-shared services, domains, invoices, tickets, orders; staff: customers, services, domains, invoices, orders, tickets – per permission). Keyboard navigation, grouped results, recently opened items, skeleton placeholders while loading.

* **App-like navigation**: pages are prefetched when a link is hovered, focused or touched (speculation rules, Chromium-based browsers; allow-list of safe pages, never downloads/exports/actions/sign-out/service pages), cross-document view transitions (content cross-fades, menu and top bar stay; off with reduced motion), flash messages as toasts (fixed corner, auto-hide except errors, pause on hover/focus, aria-live announcements; without JavaScript still shown, success hides via CSS). Sign-in pages keep the classic message box.

## Migrations, tables, columns

* `2026_11_30_000100_add_search_indexes`: indexes `idx_nx_users_last_name`, `idx_nx_users_first_name`, `idx_nx_users_company`, `idx_nx_services_name`, `idx_nx_services_search_host`, `idx_nx_ip_addresses_address`, `idx_nx_tickets_subject`; virtual generated column `nx_services.search_host` (host name/domain from `config._options`, search only).

## Routes

* `GET /search` (auth, verified) – palette search of the customer area (`?pick=servers` lists servers for "Restart server").
* `GET /admin/search` (auth, staff) – palette search of the administration.

## Settings

* `shell.prefetch` (bool, default on) – Settings → System → Interface (new group `shell` on the system settings page).

## Security-relevant change

* CSP: `script-src` ends with `'inline-speculation-rules'` (allows only inline speculation rules, i.e. JSON prefetch rules – never inline JavaScript). Added in `SecurityHeaders::contentSecurityPolicy()` after page-specific sources, so it is also present on pages with extended policies.

## Permissions, scheduler tasks, mail templates

* None so far (search groups use the existing permissions).

## Shared files touched

* `resources/views/layouts/base.twig` (`shell.css`, block `head_extra`), `layouts/customer.twig`, `layouts/admin.twig` (palette trigger, palette partial, scripts, toasts instead of `partials/flash.twig`, `data-shell`/`data-prefetch` on `.app`).
* `src/Http/SecurityHeaders.php` (CSP keyword, see above), `src/Controller/Admin/SettingsController.php` (group `shell` => "Interface" on the system page).

## Tested only against fakes

* Nothing external.

## Limitations

* Prefetch works in Chromium-based browsers only (speculation rules); view transitions in browsers with cross-document view transition support. Other browsers navigate normally.
* Staff search uses prefix matches (a word in the middle of a name is not found); customers' search matches anywhere within their own rows.
* "Recently opened" is stored per browser (localStorage) and cleared on sign-out through the menu, not when a session simply expires.
