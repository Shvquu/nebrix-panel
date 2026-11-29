# Changes: interface frame (shell)

Details: [DOCUMENTATION/INTERFACE.md](DOCUMENTATION/INTERFACE.md).

## User-visible changes

* **Command palette** (Ctrl+K / Cmd+K, "/", or the search field in the top bar) in the customer and admin areas: menu pages, commands (new ticket, top up credit, restart server → service page actions, pay invoices, order, change password, dark mode; staff: create customer/product, customer area, status page) and server-side search (customers: own and team-shared services, domains, invoices, tickets, orders; staff: customers, services, domains, invoices, orders, tickets – per permission). Keyboard navigation, grouped results, recently opened items, skeleton placeholders while loading.

* **App-like navigation**: pages are prefetched when a link is hovered, focused or touched (speculation rules, Chromium-based browsers; allow-list of safe pages, never downloads/exports/actions/sign-out/service pages), cross-document view transitions (content cross-fades, menu and top bar stay; off with reduced motion), flash messages as toasts (fixed corner, auto-hide except errors, pause on hover/focus, aria-live announcements; without JavaScript still shown, success hides via CSS). Sign-in pages keep the classic message box.

* **Notification center (bell)** in the customer and admin top bars: unread badge, dropdown with the latest entries, list pages `/notifications` and `/admin/notifications`, mark read / all read. Customers: invoice created, payment received, service ready/suspended, ticket reply/closed, maintenance/incident (when staff send the status e-mails), order under review, team invitation accepted. Staff: new ticket, order held for fraud review, add-on waiting for manual setup, ticket assigned. In-app entries are created even when the e-mail is switched off. The customer menu entry "Notifications" now opens the notification center (its page and the palette link to the e-mail settings).
* **Mobile bottom navigation** in the customer area (≤ 768 px): Dashboard, Services, Invoices, Support, Menu with large touch targets and safe-area insets; "Menu" opens the side menu as a bottom sheet (modal, focus handling; `:target` fallback without JavaScript). The top bar hides the menu button and the dark-mode toggle there.
* **Micro-animations**: hover/press states for buttons and link cards, KPI values count up (`data-count-to`, admin dashboard), a pulsing dot on active/running/online status badges, smooth `<details>`; visible focus outlines; everything off with reduced motion and without layout shift.
* **Empty states**: reusable macro `macros/empty.twig` (inline SVG illustration, title, text, action) on the customer and admin list pages (see INTERFACE.md for the list), skeleton placeholders for the palette results and the notification dropdown.
* **Transactions page** for customers (`/transactions`): the existing menu entry led to a 404; it now lists the account's payments and refunds.

## Migrations, tables, columns

* `2026_11_30_000100_add_search_indexes`: indexes `idx_nx_users_last_name`, `idx_nx_users_first_name`, `idx_nx_users_company`, `idx_nx_services_name`, `idx_nx_services_search_host`, `idx_nx_ip_addresses_address`, `idx_nx_tickets_subject`; virtual generated column `nx_services.search_host` (host name/domain from `config._options`, search only).
* `2026_11_30_000101_create_user_notifications`: tables `nx_user_notifications` (user, audience customer/staff, type, title_key, params JSON, link, dedupe_key, read_at, created_at; FK to `nx_users` ON DELETE CASCADE) and `nx_notification_cursors` (collector cursors).

## Routes

* `GET /search` (auth, verified) – palette search of the customer area (`?pick=servers` lists servers for "Restart server").
* `GET /admin/search` (auth, staff) – palette search of the administration.
* `GET /transactions` (auth, verified) – the customer's payments and refunds (menu entry "Transactions", previously 404).
* `GET /notifications`, `GET /notifications/feed`, `POST /notifications/read-all`, `POST /notifications/{id}/read`, `POST /notifications/{id}/open` (auth, verified).
* `GET /admin/notifications`, `GET /admin/notifications/feed`, `POST /admin/notifications/read-all`, `POST /admin/notifications/{id}/read`, `POST /admin/notifications/{id}/open` (auth, staff).

## Settings

* `shell.prefetch` (bool, default on) – Settings → System → Interface (new group `shell` on the system settings page).
* `shell.notification_days` (int, default 90, 7–730) – retention of in-app notifications.

## Scheduler tasks

* `notifications.in_app` (every minute) – in-app entries for new tickets, fraud-review orders, add-ons to set up (staff) and accepted team invitations (owner); first run records the starting point only.
* `notifications.in_app_prune` (daily) – deletes entries older than `shell.notification_days`.

## Security-relevant change

* CSP: `script-src` ends with `'inline-speculation-rules'` (allows only inline speculation rules, i.e. JSON prefetch rules – never inline JavaScript). Added in `SecurityHeaders::contentSecurityPolicy()` after page-specific sources, so it is also present on pages with extended policies.

## Permissions, mail templates

* None (search groups and staff notifications use the existing permissions; no new mail templates).

## Shared files touched

* `resources/views/layouts/base.twig` (`shell.css`, block `head_extra`, `viewport-fit=cover` in the viewport meta tag), `layouts/customer.twig`, `layouts/admin.twig` (palette trigger, palette partial, scripts, toasts instead of `partials/flash.twig`, `data-shell`/`data-prefetch` on `.app`).
* `src/Http/SecurityHeaders.php` (CSP keyword, see above), `src/Controller/Admin/SettingsController.php` (group `shell` => "Interface" on the system page).
* `src/Notification/NotificationRouter.php` (optional `InAppNotifications` dependency; `route()` gets the optional `$uniqueKey` and calls `fromMail()`), `src/Mail/Mailer.php` (passes its idempotency key to `route()`), `src/Scheduler/Scheduler.php` (`ShellTasks` dependency and `...$this->shell->tasks()`), `config/container.php` (View factory sets the unread counter of the bell).
* `src/View/View.php` (registers `ShellTwigExtension`; `setUnreadCounter()` – views built without the container show no badge instead of failing), `public/assets/css/empty-states.css` included in `layouts/base.twig` and `help/search.twig`.
* List templates of other areas: the empty table row / message replaced by `nxe.row()` / `nxe.state()` (one line each plus the import) in `customer/orders.twig`, `customer/tickets/index.twig`, `account/{ssh_keys,api_tokens,payment_methods,team,gift_cards,referrals,partner}.twig`, `help/search.twig` and the admin list templates named in INTERFACE.md.
* `src/View/TwigExtension.php` (`status_class`: `active`, `running`, `online` → `badge-success badge-live`), `resources/views/admin/dashboard.twig` (`data-count-to` on the four KPI values).
* `layouts/customer.twig`: the menu entry "Notifications" points to `/notifications`; `layouts/admin.twig`: status page and customer area icons are hidden in the top bar below 600 px (still in menu and palette).

## Tested only against fakes

* Nothing external.

## Limitations

* Prefetch works in Chromium-based browsers only (speculation rules); view transitions in browsers with cross-document view transition support. Other browsers navigate normally.
* Staff search uses prefix matches (a word in the middle of a name is not found); customers' search matches anywhere within their own rows.
* "Recently opened" is stored per browser (localStorage) and cleared on sign-out through the menu, not when a session simply expires.
