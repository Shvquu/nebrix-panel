# Customer panel redesign – progress

Plan: `DOCUMENTATION/REDESIGN_PLAN.md` · Audit: `DOCUMENTATION/UI_UX_AUDIT.md` · Components: `DOCUMENTATION/COMPONENT_ARCHITECTURE.md` · Shell documentation: `DOCUMENTATION/INTERFACE.md`

| Phase | Scope | Status |
|---|---|---|
| 1 | Audit (structure, design system, page inventory, navigation mapping, data sources, workflows, UX findings, accessibility/performance baseline) | **done** – 2026-12-02 |
| 2 | Design foundation (tokens, Inter, Lucide-style icons, base component CSS, light/dark contrast test) | **done** – 2026-12-02 |
| 3 | App shell (navigation definition, collapsible sidebar with persisted state, drawer, top bar with menus, breadcrumbs, page header, admin alignment) | **done** – 2026-12-02 |
| 4 | Dashboard (welcome strip, KPI row, quick actions, category grid, services, finance, activity feed, status) | open |
| 5 | Customer pages (services, orders, wallet, invoices, transactions, tickets, account, store/cart) | open |
| 6 | Integration verification (ordering, payments, renewals, cancellations, actions, live status, tickets, team, referrals, API, 2FA) | open |
| 7 | Testing (PHPUnit 8.3/8.4, PHPStan, query budgets, screenshot and accessibility checks) | open |
| 8 | Final review (brief checklist, dead code, asset weight, documentation) | open |

## Phase 2 – design foundation (2026-12-02)

| Item | Done | Deviations |
|---|---|---|
| 2.1 Token sheet | `public/assets/css/ui.css` (tokens, dark values once as `--ui-dark-*`, both dark blocks alias them), loaded before `app.css`; `app.css` `:root` reduced to aliases of the old variable names | Links use a separate `--ui-link` token (brand colour darkened 12 % in light, lightened 30 % in dark via `color-mix`) because the raw accent `#7545f5` is only 3.3:1 on the dark card; semantic colours have text / tint / solid variants (`--ui-danger-solid` for buttons) for the same reason. |
| 2.2 Inter | `public/assets/fonts/critical/InterVariable.woff2` (release 4.1, 344 KB) + `LICENSE.txt`, `@font-face` with `font-display: swap`, preloaded by the existing `preload_fonts()` | One copy in `fonts/critical/` instead of `fonts/inter/` + a second copy: the existing preload helper scans `critical/`, and 344 KB twice in the repository was not worth it. Full file (the release ships no latin subset of the variable font). |
| 2.3 Icons | `macros/icons.twig` regenerated from the Lucide repository (path data only, stroke 1.75), old names aliased; one `partials/ui/icon_templates.twig` for JS-rendered rows; ISC text in `THIRD_PARTY_NOTICES.md` | `triangle-alert` / `circle-alert` are not in the current Lucide `icons/` tree; their well-known path data was written by hand. `edit` → `pencil`, `trash` → `trash`, `filter` → `funnel`, `home` → `house`, `more-horizontal` → `ellipsis` (current Lucide names). |
| 2.4 Base component CSS | buttons, icon buttons, badges, cards, KPI cards, page header, breadcrumbs, data table (priorities, stacked), form controls (+ switch, radio cards, fieldset, filters), alerts, tabs, pagination, dropdown menu, dialog base, tooltip; legacy classes mapped in the same rules; superseded rules removed from `app.css` | `empty-states.css` was kept as a separate file (the website help search links it on its own); skeletons/toasts stay in `shell.css` (MotionTest reads it). |
| 2.5 Typography | scale on `h1`–`h4`, body 15 px / 1.5, `.ui-text-*`, `.ui-label`, tabular numerals on KPIs and amounts | – |
| 2.6 Light theme + contrast test | `tests/Unit/View/ThemeContrastTest.php` (parses `ui.css`, resolves `var()`, `color-mix(in srgb)`, `rgba()` tints; 32 text pairs ≥ 4.5:1 and 5 UI pairs ≥ 3:1 per theme) | light muted text stays `#5f6b85` (the plan's `#667085` is 4.36:1 on `--ui-bg-2`). |
| Defaults | `branding.primary_color` `#7545f5`, `secondary_color` `#0d1221`, `accent_color` `#20c8e8`, `email_header_color` `#7545f5` (defaults only, `/branding.css` and the mail layout fall back to the same values; configured branding keeps overriding) | – |

## Phase 3 – application shell (2026-12-02)

| Item | Done | Deviations |
|---|---|---|
| 3.1 Navigation in PHP | `src/Shell/Navigation.php` (base: conditions, active matching), `CustomerNavigation.php`, Twig `customer_nav()`; `tests/Unit/Shell/CustomerNavigationTest.php` (every legacy href, group order of the brief, conditions, active state, German labels) | Owner decisions applied: Settings → `/account/profile#settings`, Wallet → `/invoices#top-up` (phase 5 switches both), Payment methods + Gift cards under FINANCES, Partner program after Referral program, store groups as the "Order" menu of the top bar (`placement: topbar`), Administration in the profile menu (`placement: menu`). `/account/communication` keeps an entry ("Newsletter & reviews") next to "E-mail settings" (`/account/notifications`) so nothing is removed. |
| 3.2 Sidebar partial | `partials/ui/sidebar.twig`: grouped `nav.ui-nav.p-nav`, `aria-current`, tooltips, collapse button, § 312k footer, backdrop of the drawer | The backdrop moved from `bottom_nav.twig` into the sidebar partial (the admin drawer needs it too; the bottom navigation markup is unchanged). |
| 3.3 Persisted state, no flash | `ui/boot.js` (532 B, sync in `<head>`), `ui/shell.js` (collapse + theme), cookie `nx_sidebar`, `View::globals()` → `sidebar` global, `<html data-sidebar="collapsed">` server-rendered; Playwright check: attribute present at `DOMContentLoaded` and in the HTML source | `HttpCachingTest` exempts the boot script from the "no render-blocking scripts" rule and asserts it stays < 600 B. |
| 3.4 Mobile drawer | `shell/mobile.js` generalised (top-bar button and bottom-nav "Menu", `[data-shell-main]` inert, Escape, focus return, 1023 px breakpoint); bottom navigation kept | Tooltips are rendered by `ui/tooltip.js` (one fixed `role="tooltip"` element) instead of CSS `::after`, because the scrolling rail would clip pseudo-elements. |
| 3.5 Top bar | `partials/ui/topbar.twig`, `macros/ui.twig` `ui.menu`, `ui/menu.js`; cart badge via `cart_count()` (`View::setCartCounter`, wired in `config/container.php`); theme menu (`[data-theme-set]`, system = cookie deleted); profile menu with `POST /logout`; the palette command "Toggle dark mode" calls `window.NebrixShell.toggleTheme()` | The theme menu is hidden below 640 px (the palette command stays); the "Order" button is icon-only below 768 px. |
| 3.6 Breadcrumbs + page header | `ui.breadcrumbs(items)`, `ui.page_header(o, actions)`; the layouts render `breadcrumbs` when a template sets it and expose `block page_header` | No page sets breadcrumbs yet (phase 5 replaces the "← Back" links page by page). |
| 3.7 Layout skeleton | `layouts/customer.twig` / `base.twig`: skip link, `.ui-app`, `[data-shell-main]`, `block styles` in `<head>` (dashboard, services, invoices, ticket pages moved), icon templates once per page | – |
| 3.8 Admin alignment | `src/Shell/AdminNavigation.php` (`admin_nav()`), `layouts/admin.twig` uses the shared sidebar and top bar partials (search / search button, status + customer-area links, bell, theme and profile menus) | – |
| 3.9 Dead CSS/JS | `.app/.sidebar/.nav*/.main/.topbar*/.content`, `.p-sidebar*`, `.p-brand*`, `.p-nav*`, `.p-topbar`, `.p-search`, `.p-avatar*`, `.p-nav-compact*`, the bottom-sheet rules of `shell.css` and the theme/sidebar code of `app.js` removed; `.sidebar-brand` / `.brand-mark` stay for the auth and status layouts | – |

Sizes (uncompressed): `app.css` + `shell.css` before 39 019 + 20 201 = 59 220 B; after `ui.css` 44 665 + `app.css` 24 160 = 68 825 B (+16.2 %), `shell.css` 18 640 B. JS: `app.js` 5 905 → 4 767 B, `shell/mobile.js` 3 130 → 3 542 B, new `ui/boot.js` 532 B, `ui/shell.js` 3 712 B, `ui/menu.js` 3 625 B, `ui/tooltip.js` 2 725 B (+ 9.5 KB per page).

Verified with Playwright on the demo database: Tab order skip link → sidebar → top bar → content, Escape closes the theme/profile/order menus and the drawer and returns the focus, `nx_theme` cookie written/deleted by the menu, `html[data-sidebar]` set before `DOMContentLoaded`, tooltip with `aria-describedby` in the collapsed rail, no horizontal overflow at 390 px on dashboard, services, invoices, security, tickets and store; screenshots of customer, admin, auth, status and website pages in both themes at 1440 and 390 px.

### What phases 4 and 5 can rely on

* Macros: `{% import 'macros/ui.twig' as ui %}` → `ui.menu({id, label, button, button_class, class, items})`, `ui.breadcrumbs(items)`, `ui.page_header({title, subtitle, badge, badge_tone}, actions)`; `{% set breadcrumbs = [{label, href}, …, {label}] %}` at the top of a page template; `{% block styles %}` for page stylesheets; `{% block page_header %}` renders above the content.
* Partials: `partials/ui/sidebar.twig`, `partials/ui/topbar.twig`, `partials/ui/icon_templates.twig` (add names there when JS needs a new icon).
* CSS: `.ui-*` components of `ui.css` (KPI `.ui-kpis > .ui-kpi[data-tone]`, `.ui-table[--stack]` with `th[data-priority]` / `td[data-label]`, `.ui-badge[data-tone]`, `.ui-alert[data-tone]`, `.ui-tabs[--segmented]`, `.ui-filters`, `.ui-switch`, `.ui-radio-card`, `.ui-dialog`, `.ui-menu`); tokens `--ui-*`; `--ui-link` for coloured text, `--ui-accent` for fills.
* JS: `window.NebrixShell.{setTheme, toggleTheme, setCollapsed}`, `ui/menu.js` for any `[data-menu]` block (`role="menu"`, items `role^="menuitem"`, `data-menu-keep`), `ui/tooltip.js` for any `[data-tooltip]` (`data-tooltip-side="bottom"`, `[data-tooltip-label]` suppresses it while the label is visible). Data contracts kept: `.p-nav a[href]` + `[data-palette-pages] a[href]` (palette pages), `#portal-sidebar`, `[data-shell-main]` (inert while the drawer is open), `[data-sidebar-toggle]`, `[data-sidebar-collapse]`, `[data-sheet-toggle]`, `[data-sheet-backdrop]`, `[data-theme-set]`, cookies `nx_theme` / `nx_sidebar`, `localStorage['nx.sidebar']`.
* Navigation: `CustomerNavigation::definition()` is the one place to change entries (phase 5: Wallet → `/wallet`, Settings → `/account/settings`); `Navigation::groups()` returns `placement` `sidebar | topbar | menu`.

## Phase 5 – customer pages: finance (2026-12-02)

| Date | Page | What changed | Tests |
|---|---|---|---|
| 2026-12-02 | 5.3 `/orders` | Breadcrumbs, page header with "Order now", responsive `.ui-table--stack` (priorities, numeric column), items link to their services, status + fraud badges, empty state kept; new `public/assets/css/finance.css`, generic helpers appended to `ui.css` (`/* === finance === */`) | `EmptyStateTest`, `CustomerPanelTest`, `TranslationCoverageTest`, PHPStan, screenshots `.screenshots/finance/orders-*` |
| 2026-12-02 | 5.6 `/transactions` | `Billing\TransactionRepository` (`paginateForUser`, `recentForUser`) extracted from `Shell\TransactionController`, `?type=payment|refund` segmented link tabs with counts (one grouped query), responsive table with amount tones, empty states per filter; `partials/pagination.twig` now renders `rel`, `aria-current`, "Page X of Y" (sr-only), far pages hidden on narrow screens | `tests/Feature/Finance/TransactionListTest.php`, `EmptyStateTest`, `NotificationCenterTest`, `TranslationCoverageTest`, PHPStan, screenshots `transactions-*` |
| 2026-12-02 | 5.4 `/wallet` (new) | `GET /wallet`, `POST /wallet/auto-pay` (`config/routes/shell.php`), `Customer\WalletController`, `customer/wallet.twig`: KPI row (balance, added/spent 30 days via `CreditService::summary()`), paginated ledger (`CreditService::historyPaginated()`), open top-up invoices (`InvoiceRepository::openTopUpsFor()`), top-up and gift card forms reused unchanged, auto-pay-from-credit switch (audit `wallet.auto_pay_credit_on/off`), saved-method summary; `CustomerNavigation` FINANCES › Wallet → `/wallet`, palette "Top up credit" → `/wallet#top-up`, `/invoices#top-up` kept; `public/assets/js/finance.js` (switch auto-submit, bulk bar idle state); docs `PAYMENTS.md` | `tests/Feature/WalletTest.php` (guest, ownership, pagination, CSRF 419, audit rows, setting switches), `CustomerNavigationTest`, `ShellMarkupTest`, `CommandPaletteTest`, `TranslationCoverageTest`, PHPStan, screenshots `wallet-*` |

