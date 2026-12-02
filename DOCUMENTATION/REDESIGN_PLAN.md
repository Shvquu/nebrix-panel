# Customer panel redesign – plan for phases 2–8

Phase 1 (audit) is documented in `UI_UX_AUDIT.md`; the target components are specified in
`COMPONENT_ARCHITECTURE.md`. Progress is tracked in `REDESIGN_PROGRESS.md` (repository root).

## 0. The brief (owner's wording, condensed)

Turn the Nebrix customer panel into a **premium, enterprise-grade hosting client portal**: direction "premium
cloud hosting / modern SaaS", minimalist but information-rich. Dark palette: primary background `#080B16`,
secondary `#0D1221`, card `#121A2B`, elevated `#172238`, border `#25334D`, primary accent `#7545F5`, secondary
accent `#465BFF`, highlight `#20C8E8`, success `#22C55E`, warning `#F59E0B`, danger `#EF4444`; gradients
sparingly; Inter typography with a typography scale. Unified app shell with a collapsible sidebar (expanded /
collapsed, Lucide-style icons, grouped navigation: OVERVIEW Dashboard · PRODUCTS My Services, Orders ·
FINANCES Wallet, Invoices, Transactions · SUPPORT Support Tickets, Help Center, System Status · ACCOUNT Profile,
Settings, Security, Team, Notifications, SSH Keys, Email Settings, API Access, Referral Program; tooltips when
collapsed, mobile drawer, persisted state), top bar (global search Ctrl+K over services/invoices/orders/tickets,
cart, notifications, theme selection, profile dropdown, logout). Redesigned dashboard: compact welcome (name,
customer ID, account status, registration date, wallet balance); 4 KPI cards (active services, wallet balance,
open invoices, open tickets – real values only, trends only where history exists); quick actions (order server /
webhosting / domain, open ticket, add credit); service category grid (Dedicated, VPS/KVM, Minecraft gameservers,
webhosting, domains, TeamSpeak, additional services – icon, description, count of active products, link); my
services overview; unified financial overview (balance, unpaid invoices, upcoming payments, recent transactions,
auto-renewal info); activity feed (orders, payments, activations, suspensions, ticket updates, renewals) from
existing data; compact system status component; intentional empty states; a component library
(ApplicationLayout, Sidebar, Topbar, Breadcrumbs, PageHeader, KPI cards, service cards, status badges, data
tables, search dialog, dropdowns, modals, confirmation dialogs, toasts, empty states, loading skeletons,
pagination, tabs, filters, form components); polished interactions respecting reduced motion; responsive
(desktop/laptop/tablet/mobile, no horizontal overflow); accessibility (WCAG contrast, semantic HTML, labels,
keyboard, focus, screen readers); security unchanged (backend authorization, CSRF, sessions, server-side
validation); all integrations and payment workflows preserved; **no mock data, no dead buttons, no removed
features, no new dependencies, no duplicated components, no placeholder pages.** Phases: 1 audit, 2 design
foundation, 3 app shell, 4 dashboard, 5 customer pages, 6 integration verification, 7 testing, 8 final review.

## 1. Guiding rules for every phase

1. **Routes, controllers, POST field names, permissions, settings switches and translation keys stay.** New UI
   strings are added to `resources/lang/de/ui.php` (new area file, format `[english => german]`, "Sie").
2. **One component, one place.** New CSS goes into `public/assets/css/ui.css` (tokens + component library) and
   replaces, never duplicates, the `.p-*`/`.dash-*`/`.nx-*` rules it supersedes. Old selectors are removed from
   `app.css`/`dashboard.css`/`shell.css` in the same commit as the last template that used them (grep before
   deleting; the admin layout shares `app.css` and `shell.css`).
3. **CSP-safe**: no inline styles/scripts; state only via `data-*`, classes and CSS custom properties set through
   `element.style.setProperty` in JS where unavoidable (allowed by CSP as the range slider already does).
4. **Progressive enhancement**: every page works without JavaScript (forms post, `<details>`, `:target`), JS
   adds dropdowns, dialogs, instant filters.
5. **Per-improvement rule**: one feature per commit, feature tests + `TranslationCoverageTest` + PHPStan +
   a screenshot (desktop 1440 light/dark, mobile 390) before each commit; full suite on 8.3 and 8.4 at the end of
   each phase.
6. **Admin stays usable**: changes to shared files (`app.css`, `shell.css`, macros, partials/shell) are verified
   on `/admin`, `/admin/customers`, `/admin/services/{id}` screenshots as well.

## 2. Phase 2 – design foundation

Goal: tokens, fonts, icons and the base component CSS exist and are loaded; nothing visible changes yet except
typography and colours (the old selectors are mapped onto the new tokens so the current pages already render in
the new palette).

### 2.1 Work items

| # | Item | Files |
|---|---|---|
| 2.1 | **Token sheet** `public/assets/css/ui.css` (section "tokens"): colours, spacing scale, typography scale, radii, shadows, z-index, motion, layout sizes (see §2.2). Loaded from `layouts/base.twig` **before** `app.css` so the legacy variables (`--bg`, `--surface`, `--border`, …) are aliased to the new ones in `app.css` (`--bg: var(--ui-bg)` …) and both old and new selectors render the new palette. | `public/assets/css/ui.css` (new), `public/assets/css/app.css` (`:root` blocks become aliases; the duplicated dark block is reduced to the attribute selector + media query that only set `--ui-scheme`), `resources/views/layouts/base.twig` |
| 2.2 | **Inter self-hosted**: `public/assets/fonts/inter/Inter-Variable.woff2` (variable, latin + latin-ext subset, `wght 100–900`; or static 400/500/600/700 if smaller) + `public/assets/fonts/inter/LICENSE.txt` (SIL Open Font License 1.1 – required by the licence, no attribution in the UI needed) and `public/assets/fonts/critical/` symlink-free copy of the variable file so `preload_fonts()` preloads it; `@font-face { font-family: "Inter"; font-display: swap; src: url("../fonts/inter/Inter-Variable.woff2") format("woff2"); font-weight: 100 900; }` + `font-feature-settings: "cv11", "ss01"` optional, `font-variant-numeric: tabular-nums` on numbers. `font-src 'self'` already allows it. Add `THIRD_PARTY_NOTICES.md` entry. | `public/assets/fonts/**`, `public/assets/css/ui.css`, `THIRD_PARTY_NOTICES.md`, `DOCUMENTATION/PERFORMANCE.md` (fonts paragraph) |
| 2.3 | **Lucide-style icons without a dependency**: new macro file `resources/views/macros/icons.twig` keeps the signature `i.icon(name, class)` and the 24×24 stroke conventions (`stroke-width` 1.75, round caps), but the branches become the Lucide path data for the names in use plus the new ones (`layout-dashboard, server, box, package, shopping-cart, receipt, wallet, arrow-left-right, life-buoy, book-open, activity, user, settings, shield-check, users, bell, key-round, mail, code-2, gift, chevron-left/right/down, panel-left, sun, moon, monitor, search, log-out, plus, x, check, alert-triangle, info, circle-alert, clock, trending-up, globe, gamepad-2, headphones, hard-drive, cloud, refresh-cw, copy, external-link, more-horizontal, filter, download, file-text, credit-card, sparkles, badge-check, log-in, pause, play, power, terminal, database, network, tag, eye, eye-off, arrow-right, arrow-up-right, calendar, hash, percent, zap, lock, upload, rocket, star, layers, cpu, home, list, sliders-horizontal, palette, link, edit, trash`). Lucide is ISC-licensed: copy only the path data into the Twig file and add the licence text to `THIRD_PARTY_NOTICES.md`. The old names stay as aliases (`dashboard` → `layout-dashboard`, `services` → `layers`, `support` → `life-buoy`, `invoice` → `receipt`, `transactions` → `arrow-left-right`, `theme` → `moon`, …) so no template breaks. For JS-rendered lists (palette, bell, toasts) add one partial `partials/ui/icon_templates.twig` rendering `<template data-icon="name">` once per page (replaces the two per-partial template loops). An inline `<svg><symbol>` sprite is **not** used: `<use href="#id">` would require the sprite in every page and breaks when the DOM is `inert`-ed in parts; inline SVG per use stays (gzip makes repeats cheap). | `resources/views/macros/icons.twig`, `resources/views/partials/ui/icon_templates.twig` (new), `THIRD_PARTY_NOTICES.md` |
| 2.4 | **Base component CSS** in `ui.css`: buttons (`.ui-btn` + variants/sizes/icon-only), badges (`.ui-badge` with `data-tone`), cards (`.ui-card`, `.ui-card__header/__body/__footer`), KPI card, page header, breadcrumbs, data table, form controls (restyle the existing `input/select/textarea`, `.form-row`, `.help`, `.field-error`, `.checkbox`, add `.ui-switch`, `.ui-radio-cards`, `.ui-fieldset`), tabs, filters bar, pagination, empty state (restyle `.nx-empty*` – class names kept for `EmptyStateTest`), skeleton (`.nx-skeleton*` kept), toast (`.nx-toast*` kept), dialog base (`.ui-dialog`), dropdown menu (`.ui-menu`), tooltip (`.ui-tooltip`). Legacy classes `.btn`, `.badge`, `.card`, `.table` are **mapped** (`.btn { @extend-like rules }` – in plain CSS: the legacy selectors are listed alongside the new ones in the same rule blocks) so untouched pages pick up the new look immediately. | `public/assets/css/ui.css`, `public/assets/css/app.css` (delete rules now defined in `ui.css`) |
| 2.5 | **Typography scale** applied: `h1`–`h4`, `.ui-text-*` utilities, `body` 15 px → `--ui-text-base` (15 px, 1.5), small 13 px, caption 12 px; letter-spacing for uppercase labels; `tabular-nums` for amounts. | `ui.css`, `app.css` |
| 2.6 | **Light theme** derived from the dark palette (same hue family, see §2.2) so the existing toggle keeps working; contrast of every token pair verified ≥ 4.5:1 (text) / 3:1 (UI) in both themes with a small PHP script in `tests/Unit/View/ThemeContrastTest.php` that parses `ui.css` `:root` blocks and asserts the ratios (no new dependency, pure arithmetic). | `tests/Unit/View/ThemeContrastTest.php` (new) |
| 2.7 | Screenshots of `/dashboard`, `/services`, `/invoices`, `/admin` in both themes to confirm nothing broke; commit "Add the design tokens, Inter and the icon set (phase 2)". | `.screenshots/` (not committed) |

### 2.2 Mapping of the brief's palette onto the CSS variables

Naming: new tokens are prefixed `--ui-` and defined on `:root` (light) with the dark values under
`:root[data-theme="dark"]` **and** `@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) }` –
the same two-block mechanism the panel already uses (the theme cookie + `branding.default_theme` keep working;
`color-scheme` is set accordingly). To avoid the duplication the dark values are written once as
`--ui-dark-*` constants on `:root` and the two dark blocks only contain `--ui-bg: var(--ui-dark-bg)` … lines.

| Token | Dark (brief) | Light (derived) | Replaces |
|---|---|---|---|
| `--ui-bg` | `#080B16` | `#F5F7FB` | `--bg` |
| `--ui-bg-2` (secondary / sidebar) | `#0D1221` | `#0D1221` sidebar stays dark in light mode (brand-secondary today), content surface-2 `#EEF1F7` | `--surface-2`, `--sidebar-bg` |
| `--ui-card` | `#121A2B` | `#FFFFFF` | `--surface` |
| `--ui-elevated` (popovers, hover rows, dialogs) | `#172238` | `#FFFFFF` + stronger shadow | new |
| `--ui-border` | `#25334D` | `#DDE3EE` | `--border` |
| `--ui-border-strong` | `#324463` | `#C8D1E0` | new |
| `--ui-text` | `#EEF2FA` | `#111827` | `--text` |
| `--ui-text-2` (secondary) | `#B4BED3` | `#4B5563` | new |
| `--ui-text-muted` | `#8391AD` (≥ 4.5:1 on card) | `#667085` | `--text-muted` |
| `--ui-accent` | `#7545F5` | `#6D3AF0` (4.6:1 on white for text use; buttons use white text on `#7545F5` ≥ 4.5:1) | `--brand-primary` default; **`/branding.css` continues to override `--brand-primary`**, and `--ui-accent` is defined as `var(--brand-primary, #7545F5)` so admin branding still works; the default setting value changes to `#7545F5` (`config/settings.php`, migration-free: defaults only) |
| `--ui-accent-2` | `#465BFF` | `#3D4FE0` | `--brand-accent` role in gradients (`--p-grad` → `--ui-gradient: linear-gradient(135deg, var(--ui-accent), var(--ui-accent-2))`, used only on the brand mark, the primary button and one hero element) |
| `--ui-highlight` | `#20C8E8` | `#0E9BB8` | `--brand-accent` (focus rings keep the accent, highlight is for info/links in data) |
| `--ui-success` / `-bg` | `#22C55E` / `rgba(34,197,94,.14)` | `#15803D` / `#DCFCE7` | `--success*` |
| `--ui-warning` / `-bg` | `#F59E0B` / `rgba(245,158,11,.14)` | `#B45309` / `#FEF3C7` | `--warning*` |
| `--ui-danger` / `-bg` | `#EF4444` / `rgba(239,68,68,.14)` | `#B91C1C` / `#FEE2E2` | `--danger*` |
| `--ui-info` / `-bg` | `#60A5FA` / `rgba(70,91,255,.16)` | `#1D4ED8` / `#DBEAFE` | `--info*` |
| `--ui-neutral-bg` | `#1A2439` | `#E9EDF5` | `--neutral-bg` |
| `--ui-focus` | `#20C8E8` (2 px outline + 2 px offset) | `#7545F5` | ad-hoc `outline` colours |
| spacing | `--ui-space-1..10` = 4, 8, 12, 16, 20, 24, 32, 40, 48, 64 px | | literal rems |
| radius | `--ui-radius-sm 6px`, `-md 10px`, `-lg 14px`, `-xl 18px`, `-pill 999px` | | `--radius`, `--p-radius`, literals |
| shadow | `--ui-shadow-sm`, `-md`, `-lg` (dark: low-alpha black + 1 px inset border highlight; light: today's values) | | `--shadow`, literals |
| type | `--ui-font: "Inter", "Segoe UI", system-ui, …`; `--ui-text-xs .75rem`, `-sm .8125rem`, `-base .9375rem`, `-md 1.0625rem`, `-lg 1.25rem`, `-xl 1.5rem`, `-2xl 1.875rem`; weights 400/500/600/700 | | `--font` |
| motion | `--ui-dur-fast 120ms`, `-base 180ms`, `-slow 260ms`, `--ui-ease cubic-bezier(.2,.8,.2,1)`; all zeroed under `prefers-reduced-motion: reduce` | | literals |
| layout | `--ui-sidebar-w 264px`, `--ui-sidebar-collapsed-w 72px`, `--ui-topbar-h 64px`, `--ui-content-max 1440px`, `--ui-gutter 16px` (mobile) / 24 px / 32 px | | literals |

Dark theme is the **primary** design; light must pass the same contrast test. Status page (`.st-*`), auth pages
and the admin reuse the same tokens, so they follow automatically.

### 2.3 Dependencies and acceptance

Depends on nothing. Accepted when: `ui.css` loads before `app.css`; both themes render every existing page
without visual regressions beyond colour/typography (screenshots compared manually); `ThemeContrastTest` passes;
`MotionTest` still finds its reduced-motion blocks (keep `shell.css` blocks or move them and update the test in
the same commit); `font/woff2` is served with `font-src 'self'`; `THIRD_PARTY_NOTICES.md` lists Inter (OFL 1.1)
and Lucide (ISC); PHPStan and the Shell/Dashboard test groups pass.

## 3. Phase 3 – application shell

Goal: the unified shell (sidebar, top bar, breadcrumbs, page header, mobile drawer) for the customer layout, with
the admin layout switched to the same partials where they are shared (brand, topbar actions, bell, palette,
toasts) so there is one implementation.

### 3.1 Work items

| # | Item | Files |
|---|---|---|
| 3.1 | **Navigation definition in PHP**, not in Twig: `src/Shell/CustomerNavigation.php` returns the groups `overview`, `products`, `finances`, `support`, `account` (+ `order` quick group and `staff`) as `[{key, label, items: [{label, href, icon, match (prefix|exact), when (closure over settings/user), badge?}]}]`, evaluated with the same conditions the current `customer.twig` uses (`system.tickets_enabled`, `support.help_center_enabled`, `referral.enabled`, `partner.enabled`, `giftcard.enabled`, `newsletter.enabled or reviews.enabled`, `payments.stripe.*`, `api.enabled`, `can('admin.access')`). Exposed through a Twig function `customer_nav()` (`ShellTwigExtension`). Unit test `tests/Unit/Shell/CustomerNavigationTest.php` asserts every href of today's sidebar is still present (regression guard for "no removed features"). | `src/Shell/CustomerNavigation.php`, `src/Shell/ShellTwigExtension.php`, test |
| 3.2 | **Sidebar partial** `partials/ui/sidebar.twig` (`<aside class="ui-sidebar" id="portal-sidebar" data-sidebar>`): brand, grouped `<nav class="p-nav">` (class kept for `palette.js` page collection; `aria-label`, group headings as `<div class="ui-nav__group">` with `id` + `aria-labelledby` lists), links with `aria-current="page"` and `data-tooltip` (label) for the collapsed state, collapse button at the bottom, footer with the § 312k links (`/cancel-contract`, `/withdraw-contract`) and copyright. Collapsed = `html[data-sidebar="collapsed"]` → 72 px rail, icons only, tooltips via `.ui-tooltip` (CSS `::after` from `data-tooltip` + `role="tooltip"` element on focus for screen readers). | `resources/views/partials/ui/sidebar.twig` (new), `layouts/customer.twig` |
| 3.3 | **Persisted sidebar state, no flash**: `public/assets/js/ui/boot.js` – a tiny (< 400 B) **external** script included in `<head>` **without `defer`** (`<script src="{{ asset('js/ui/boot.js') }}"></script>`, allowed by `script-src 'self'`) that reads `localStorage.getItem('nx.sidebar')` (`try/catch`) and sets `document.documentElement.dataset.sidebar = 'collapsed'` before first paint; the toggle (`ui/shell.js`) writes the key and the attribute. Additionally the toggle sets a cookie `nx_sidebar=collapsed` so the server can render `data-sidebar` on `<html>` (`View::globals()` reads it like `nx_theme`) – then even the boot script is only a fallback for stale pages; cross-document view transitions keep the rail stable. Below 1024 px the attribute is ignored by CSS (drawer mode). | `public/assets/js/ui/boot.js` (new), `public/assets/js/ui/shell.js` (new, replaces the sidebar/theme parts of `app.js`), `src/View/View.php` (one line), `layouts/base.twig` |
| 3.4 | **Mobile drawer**: the sidebar becomes a left drawer ≤ 1023 px (`.ui-sidebar.is-open`, backdrop, `inert` main, Escape, focus trap) – reuse and extend `shell/mobile.js` logic (today a bottom sheet). Keep the **bottom navigation** (`partials/shell/bottom_nav.twig`, `MobileNavigationTest` asserts its markup) and let its "Menu" item open the drawer. Decision: keep the bottom bar (it is tested and good UX) and present the drawer from the left as the brief asks. | `public/assets/js/shell/mobile.js`, `shell.css` → `ui.css`, `partials/shell/bottom_nav.twig` (unchanged markup) |
| 3.5 | **Top bar partial** `partials/ui/topbar.twig`: menu/collapse button (`[data-sidebar-toggle]`), search field (`[data-palette-trigger]`, unchanged contract), actions: cart with count badge (new Twig function `cart_count()` → `Nebrix\Billing\Cart\CartService::count($userId)` as `StoreController` already uses it, one query per page; shown only when > 0), bell (`partials/shell/bell.twig` unchanged), **theme menu** (`[data-menu]` dropdown with Light / Dark / System radios; writes the `nx_theme` cookie – `system` = delete cookie; replaces the single toggle but keeps `[data-theme-toggle]` on the "Dark" item so the palette command still works), **profile dropdown** (avatar + name, menu: Profile, Security, Team, Administration (staff), divider, Sign out as a `POST /logout` form button). | `resources/views/partials/ui/topbar.twig`, `partials/ui/menu.twig` (macro), `public/assets/js/ui/menu.js` (new: one dropdown implementation – `aria-expanded`, `role="menu"`/`menuitem(radio)`, arrow keys, Escape, outside click, focus return – also adopted by `notifications.js` for its panel in phase 5), `src/Shell/ShellTwigExtension.php` (`cart_count`) |
| 3.6 | **Breadcrumbs + page header**: macro `ui.breadcrumbs(items)` (`<nav aria-label="Breadcrumb"><ol>…` with `aria-current`) and `ui.page_header({title, subtitle, breadcrumbs, actions block})`; templates set `{% set breadcrumbs = [...] %}` and the layout renders them above the content; the "← Back" links in `.muted` paragraphs are replaced page by page in phase 5. | `resources/views/macros/ui.twig` (new), `layouts/customer.twig` |
| 3.7 | **Layout skeleton** `layouts/customer.twig`: `<div class="ui-app" data-shell data-prefetch>` → sidebar partial, `<div class="ui-main">` → topbar partial, `<main class="ui-content p-content" id="main" tabindex="-1">` (skip link `<a class="ui-skip" href="#main">` as first body child), toasts, breadcrumbs/page header, `block content`, bottom nav, palette. `.app > .main` contract of `mobile.js` is migrated in the same commit. `dashboard.css` and other page sheets move from `block content` into `block head_extra` (`{% block styles %}`). | `layouts/customer.twig`, `layouts/base.twig`, `shell.css`, `app.css` |
| 3.8 | **Admin alignment**: `layouts/admin.twig` uses the same `partials/ui/topbar.twig` (with `area: 'admin'` switches for the search action, status/customer-area links) and the sidebar partial fed by an `AdminNavigation` built from today's `admin.twig` list (same `can()` conditions). Collapse/theme/profile menu work identically. | `layouts/admin.twig`, `src/Shell/AdminNavigation.php` |
| 3.9 | Remove dead shell CSS (`.sidebar`, `.p-sidebar.is-collapsed`, `.p-nav*`, `.p-topbar`, `.p-icon-btn`, `.p-avatar*`, `.p-brand*`, `.sidebar-toggle`, `.nav*`) once no template references them; `app.js` loses the sidebar/theme code. | `app.css`, `app.js` |

### 3.2 Dependencies and acceptance

Depends on phase 2. Accepted when: all sidebar hrefs of commit `bcb89e0` are present (unit test); the palette still
lists pages (`CommandPaletteTest`), the bell (`NotificationCenterTest`), bottom nav (`MobileNavigationTest`), toasts
(`NavigationTest`) pass unchanged; collapsed state survives navigation and reload without a flash (screenshot
pair + a Playwright check that `html[data-sidebar]` is set before `DOMContentLoaded`); keyboard: Tab order
skip link → sidebar → topbar → content, Escape closes every menu/drawer, focus returns; 390 px has no horizontal
overflow (`document.documentElement.scrollWidth <= innerWidth` in the screenshot script); admin screenshots fine.

## 4. Phase 4 – dashboard

Goal: `/dashboard` as the brief describes, built from the component library and the existing data sources; the
customizable widget system (`DashboardLayout`, `nx_dashboard_preferences`, tests in `tests/Feature/Dashboard/`)
is **kept** – the new sections become widgets with new ids where needed so saved layouts keep working.

| # | Item | Files |
|---|---|---|
| 4.1 | **Welcome strip** (compact, no hero): name, customer number (`C<id>`, copy button), account status badge (`auth_user.status`), "Customer since" date, wallet balance, three quick icon actions; replaces `.p-profile`. | `customer/dashboard.twig`, `ui.css` |
| 4.2 | **KPI row** widget `kpis` (new widget id, default position after the welcome strip): Active services (`COUNT(*) … status='active'` own + shared with `services.view`), Wallet balance, Open invoices (count + total, link `/invoices`), Open tickets (count, hidden when tickets are disabled → 3 cards). Values via a new `DashboardWidgets::kpis()` (≤ 3 queries; shared count from `TeamService::sharedServices()` already loaded for the services widget – share the result). Trend line only on the wallet card when `SpendingChart` has ≥ 2 months of data ("spent last 30 days" delta); no other trends (no history). `data-count-to` on the numbers for the existing count-up. | `src/Dashboard/DashboardWidgets.php`, `src/Dashboard/DashboardLayout.php` (`WIDGETS` + default order), `customer/dashboard/_kpis.twig`, `tests/Feature/Dashboard/KpiTest.php` |
| 4.3 | **Quick actions** widget `actions`: Order server (`/store?group=server`), Order webhosting (`/store?category=webhosting`), Order domain (`/store?category=domain`), Open ticket (`/tickets/create`, when enabled), Add credit (`/invoices#top-up` or `/wallet#top-up` after 5.4, when `payments.credit.enabled`); hidden entries when the customer group has `can_order = false` (use `CustomerGroupRepository`) or the category has no orderable product (`ProductRepository::orderable()`, already loaded for the services widget). | `customer/dashboard/_actions.twig`, `DashboardWidgets.php` |
| 4.4 | **Service category grid** widget `categories`: one tile per `ProductCategory` with the brief's naming (Dedicated → `dedicated`, VPS/KVM → `vps` + `lxc`, Minecraft gameservers → `minecraft` (label from `ProductCategory::labels()`, "Game servers"), Webhosting, Domains, TeamSpeak, Additional services → `nextcloud` + unknown), icon, one-line description (new translated strings), count of active products, link to `/services?category=<key>` (the service list gains a `category` filter in 5.1; until then `/services?q=`) and an "Order" link when orderable. Counts come from the already loaded cards (`by_group` → regroup by category). Replaces the `.p-tabs` tab strip; the `[data-tabs]` JS stays for other uses until 5.x removes it. | `customer/dashboard/_categories.twig`, `DashboardWidgets.php` |
| 4.5 | **My services overview** widget `services` (kept id): the new service card component (`COMPONENT_ARCHITECTURE.md` §Service Card), own + shared ("Shared with me" label on the card), max 6 with "All services" link; sparklines and labels unchanged (`cards.js`, `sparklines.js`, `labels.js`). | `customer/dashboard/_services.twig`, `customer/services/_card.twig` |
| 4.6 | **Financial overview** widget `finance` (replaces `invoices`, `payments`, `credit` – keep the three ids as aliases in `DashboardLayout::merge()` so stored layouts map onto `finance`): balance + auto-renewal info (`credit.auto_pay`, saved-method autopay via `PaymentMethodRepository::defaultFor` + `auto_pay_saved`), unpaid invoices (count/total, top 3 with "Pay"), upcoming payments (`UpcomingPayments`, top 4), recent transactions (last 3 from the `/transactions` query, extracted into `src/Billing/TransactionRepository::recentForUser()`), links to `/invoices`, `/transactions`, wallet. One card, tabs inside (`ui.tabs`). The yellow "unpaid invoices" alert on top is removed (information now in KPI + finance card) **except** when an invoice is overdue (keeps the urgency). | `customer/dashboard/_finance.twig`, `DashboardWidgets.php`, `DashboardLayout.php`, `src/Billing/TransactionRepository.php` (new, moves the SQL from `Shell\TransactionController`) |
| 4.7 | **Activity feed** widget `activity`: `src/Dashboard/ActivityFeed.php` builds the last 10 events for the user from existing tables with one `UNION ALL` query (each branch scoped by `user_id`): orders placed (`nx_orders.created_at`), payments/refunds (`nx_transactions`, status completed), invoices created/paid (`nx_invoices.created_at`, `paid_at`; renewals = `type='renewal'`), service activated/suspended/terminated/cancelled (`nx_services.provisioned_at`, `suspended_at`, `terminated_at`, `cancelled_at`), package changes (`nx_service_changes`), ticket updates (`nx_ticket_messages` where `is_staff=1`, ticket closed), credit changes (`nx_credit_ledger`), team membership accepted (`nx_account_members.accepted_at` for owner). Rendered with icon, translated title key + params (same approach as `nx_user_notifications`), relative time, link. Empty state when nothing. Feature test with seeded rows. Query budget: 1 statement. | `src/Dashboard/ActivityFeed.php` (new), `customer/dashboard/_activity.twig`, `tests/Feature/Dashboard/ActivityFeedTest.php` |
| 4.8 | **Compact system status** widget `status` (replaces `news`; alias): overall state dot + label, component groups as a compact list (`StatusService::overview()` is already loaded), next maintenance, link to `/status`; blog posts move to a small "News" list inside the same card when `blog.enabled`. The 72 h maintenance banner stays (it is an alert, not a widget). | `customer/dashboard/_status.twig` |
| 4.9 | Keep `onboarding`, `tickets`, `community` widgets, restyled with the components; `figures` is removed (support PIN moves to the welcome strip's "Support PIN" popover and to `/account/security`; product count and monthly costs move into the finance card). `DashboardLayout::WIDGETS` therefore becomes `onboarding, kpis, actions, categories, services, finance, activity, tickets, status, community`; `merge()` maps old ids (`invoices|payments|credit → finance`, `news → status`, `figures → dropped`) so `DashboardLayoutTest` cases are updated, not deleted. | `DashboardLayout.php`, `tests/Feature/Dashboard/DashboardLayoutTest.php` |
| 4.10 | Empty states for every widget via `macros/empty.twig` (compact variant), skeleton markup for the sparkline area, `data-count-to` KPIs, reduced motion respected. Remove `.p-profile`, `.p-tabs`, `.p-stat*`, `.dash-figures`, `.dash-credit` CSS. | `empty-states.css`, `dashboard.css`, `app.css` |

Dependencies: phases 2–3. Acceptance: `/dashboard` ≤ 26 statements (`QueryCountTest`; aim ≤ 20), all
`tests/Feature/Dashboard/*` green (updated for the new widget ids), no value on the page that is not computed from
the database, every button/link resolves to an existing route, screenshots desktop/mobile/light/dark, the
customize panel still reorders and hides the new widgets, keyboard reachability of every action.

## 5. Phase 5 – customer pages

Order: services → orders → wallet/invoices/transactions → tickets → account pages → store/cart (the store is the
most complex; it gets the new components last). Each page: page header + breadcrumbs, data table or cards from
the library, filters, empty state, mobile layout, no horizontal overflow.

| # | Page(s) | Work | Files |
|---|---|---|---|
| 5.1 | `/services`, `_card`, `_table` | New service card and the responsive data table (column priorities, row action menu), `category` query filter (`ServiceCards::listing()` gets `$category`), status filter chips (active/suspended/pending/cancelled), tag filter kept, bulk bar only shown when ≥ 1 selectable service and collapsed until a selection exists (JS) – but still rendered for no-JS. | `customer/services/index.twig`, `_card.twig`, `_table.twig`, `src/Dashboard/ServiceCards.php`, `dashboard/bulk.js`, `cards.js` |
| 5.2 | `/services/{id}` + sub-pages (`console`, `game_console`, `credentials`, `package`, `dns`, `snapshots`, `graphs`, `rdns`, `software`, `mods`, `addon_cancel`) | Page header with status badge + live power dot + primary actions; the "Management" card becomes an action bar (`partials/service_actions.twig` restyled, confirmations through the confirmation dialog component with the same `data-confirm` attribute → the JS upgrades `data-confirm` forms to the dialog, no template change needed), tabs for Overview / Add-ons / Server features; breadcrumbs `My services › <name> › <sub-page>`. No controller changes. | `customer/services/show.twig` and partials, `partials/service_actions.twig`, `public/assets/js/ui/confirm.js` (replaces the `window.confirm` branch in `app.js`) |
| 5.3 | `/orders` | Data table with order number, date, items, total, status (+ fraud badges), link to services; empty state kept (`EmptyStateTest`). | `customer/orders.twig` |
| 5.4 | **Wallet** `GET /wallet` (new route in `config/routes/shell.php`, `auth`+`verified`), `Customer\WalletController::show` → `customer/wallet.twig`: balance, auto-pay-from-credit switch (posts to the existing `POST /account/profile`? – no: profile validation requires all fields; instead add `POST /wallet/auto-pay` handled by the new controller writing `auto_pay_credit` through `CustomerService`/`UserRepository` with audit log and a feature test), top-up form (`POST /invoices/top-up`, unchanged), gift-card redemption (`POST /account/gift-cards/redeem` when enabled, unchanged), saved-method autopay summary (link `/account/payment-methods`), full credit ledger (`CreditService::history()` paginated – add `historyPaginated()`), recent transactions link. `/invoices#top-up` keeps working (the top-up form stays on `/invoices` as a compact block **or** redirects `#top-up` → wallet: keep both to avoid dead links in e-mails/palette; the palette command "Top up credit" points to `/wallet#top-up`). Sidebar entry FINANCES › Wallet. | `config/routes/shell.php`, `src/Controller/Customer/WalletController.php`, `customer/wallet.twig`, `src/Billing/CreditService.php`, `tests/Feature/WalletTest.php`, `resources/lang/de/ui.php` |
| 5.5 | `/invoices`, `/invoices/{id}` | Header with KPIs (open total, overdue count), filters (status, year), responsive table, spending chart collapsed behind a "Show spending" disclosure when fewer than 2 months have data, bulk-pay bar as in 5.1, shared-account invoices section; invoice detail: summary card, line items table, payment methods as a radio-card list posting the same `gateway` field, documents (PDF/XML) buttons, payment history. | `customer/invoices/index.twig`, `_spending.twig`, `show.twig` |
| 5.6 | `/transactions` | Responsive table + pagination component; filter by type (payment/refund) via query (`TransactionRepository`). | `customer/transactions.twig`, `src/Controller/Shell/TransactionController.php` |
| 5.7 | `/tickets`, `/tickets/create`, `/tickets/{id}` | List with status chips and search (`q` on subject, server-side), conversation view (message bubbles, staff vs customer, attachments), reply composer with upload component, rating card, close in a confirmation dialog. | `customer/tickets/*.twig`, `support.js` |
| 5.8 | Account: `/account/profile`, `/account/security`, `/account/team`, `/account/notifications`, `/account/communication`, `/account/ssh-keys`, `/account/api-tokens`, `/account/payment-methods`, `/account/referrals`, `/account/gift-cards`, `/account/partner`, `two_factor_setup`, `team_invitation` | Shared "account" sub-navigation (tabs under the page header generated from `CustomerNavigation` group `account`), forms from `macros/forms.twig` (extended with `switch`, `radio_cards`, `fieldset`), security: sessions table with parsed device summary (small PHP helper `src/Auth/UserAgentSummary.php` → "Chrome on Linux", raw string in a `title`), login history compact, 2FA card with steps; team: member cards with a dropdown for Edit/Remove; notifications: per-event switches; e-mail settings = `/account/notifications` with a link card to `/account/communication` (both routes stay). | `resources/views/account/*.twig`, `macros/forms.twig`, `src/Auth/UserAgentSummary.php` + unit test |
| 5.9 | `/notifications`, `/help` entry, `/status` entry | Notification center list with the new list component; **Help center** stays on the website layout (public SEO pages) but gets an "Open in the panel" header link back, and the sidebar entry opens it in the same tab (no change); **System status** likewise stays public – the panel shows the compact widget and the sidebar link. (Decision recorded; see open questions.) | `shell/notifications.twig` |
| 5.10 | `/store`, `/store/{slug}`, `/cart` | Product cards with equal heights, group chips → filter bar, game grid, configurator sliders restyled, cart summary as a sticky aside on desktop; the GET/POST forms and field names stay byte-identical. | `customer/store/*.twig`, `customer/cart/index.twig`, `orders.css` → `ui.css` |
| 5.11 | Auth pages (`layouts/auth.twig`, `auth/*.twig`) and `contract/*.twig`, `status/*.twig` | Tokens/components only, no layout change. | templates |
| 5.12 | After each page: delete the superseded CSS (`.p-empty`, `.p-chips`, `.p-cycle-*`, `.p-package*`, `.message*`, `.timeline`, …) and translation keys that are no longer used (only from `resources/lang/de/*` files owned by the redesign; `de.php` is left untouched). | CSS, lang |

Dependencies: phase 3 (shell) and phase 4 (service card, finance components). Acceptance per page: feature tests
of the page green, `TranslationCoverageTest`, PHPStan, screenshots (desktop/mobile/light/dark), keyboard walk-through
of every interactive element, no horizontal overflow at 390 px, every link/button leads to an existing route.

## 6. Phase 6 – integration verification

Not a UI phase: a checklist executed against the demo database with fakes (`tests/Support/Fake*.php`) and the
existing feature tests – every workflow of `UI_UX_AUDIT.md` §5 is exercised once through the new templates:

* order → cart → checkout → invoice → pay with credit (`PaymentFlowTest`, `CartTest`, `OrderLifecycleTest`),
  Stripe/PayPal start + return against the fake gateways (`SavedPaymentMethodTest`, `PaymentFlowTest`),
  bulk pay (`BulkActionsTest`);
* renewal/suspension banners (`BillingAutomationTest`), cancellation + withdrawal (`CancellationTest`), package change
  (`ServiceChangeTest`), add-ons and cycle change (`AddonTest`, `BillingCycleTest`);
* service actions/bulk/live status/console (`ServerSelfServiceTest`, `LiveStatusTest`, `GameConsoleTest`,
  `GamePlayNowTest`, `ModInstallerTest`, `DnsRecordsTest`, `SshKeyTest`);
* tickets with attachments and rating (`TicketWorkflowTest`, `TicketAttachmentTest`), help center suggestions;
* team (`TeamAccessTest`, `TeamOwnerGroupRestrictionTest`): shared services on the list, dashboard, palette;
* referrals/partner/gift cards (`ReferralTest`, `Finance/*`), API tokens (`ApiTest`), 2FA/sessions
  (`AuthenticationTest`, `SecurityHardeningTest`), notifications (`Shell/NotificationCenterTest`,
  `Support/NotificationPreferencesTest`), Discord (`DiscordTest`).

Each item is ticked in `REDESIGN_PROGRESS.md` with the test class that covers it; anything only covered by fakes
is listed as "tested against a mock only".

## 7. Phase 7 – testing

* Full PHPUnit suite on PHP 8.3 and 8.4, PHPStan.
* `QueryCountTest` budgets unchanged or lowered.
* New tests: `CustomerNavigationTest` (all hrefs), `ThemeContrastTest`, `KpiTest`, `ActivityFeedTest`,
  `WalletTest`, `UserAgentSummaryTest`, a `ShellMarkupTest` asserting skip link, `aria-current`, `html[data-sidebar]`
  rendering from the cookie, the theme menu and the profile menu markup.
* **Playwright screenshot pass** (local script in the scratchpad, not a dependency): every customer route of the
  inventory at 1440/1024/768/390 in light and dark, with `reducedMotion: 'reduce'` and once with `'no-preference'`;
  the script asserts `scrollWidth <= innerWidth`, no console errors, and runs a small **axe-like check without
  dependencies**: for every page it evaluates in the browser (a) all `img` have `alt`, (b) all form controls have a
  label/`aria-label`, (c) all buttons/links have an accessible name, (d) exactly one `h1`, (e) `main` exists and the
  skip link targets it, (f) no element with `tabindex > 0`, (g) focusable elements inside `[hidden]`/`inert` are not
  reachable, (h) computed contrast of text nodes against their background ≥ 4.5:1 (sampled: body text, muted text,
  badges, buttons, sidebar) using `getComputedStyle` – a pure-JS contrast function. Results go into
  `REDESIGN_PROGRESS.md`.
* Keyboard script: Tab through `/dashboard`, `/services/{id}`, `/invoices/{id}`, `/tickets/{id}`, open/close every
  menu, dialog and the drawer with keyboard only.

## 8. Phase 8 – final review

Compare against the brief line by line (checklist in `REDESIGN_PROGRESS.md`), remove dead CSS/JS (grep for every
class in `app.css`/`shell.css`/`dashboard.css` against `resources/views` and `public/assets/js`), check asset
weights (target: ≤ 60 KB CSS and ≤ 50 KB JS per page uncompressed), update `DOCUMENTATION/INTERFACE.md`,
`DASHBOARD.md`, `PERFORMANCE.md` (fonts), `ADMIN_GUIDE.md` note on the new default theme colours, write
`CHANGES-ui.md` for the lead, final full test run 8.3/8.4 + PHPStan.

## 9. Risks

| Risk | Mitigation |
|---|---|
| Shared CSS/JS breaks the administration | Phase 2/3 screenshots of admin pages; admin layout migrated to the shared partials in 3.8; admin-only rules stay in `app.css`. |
| Feature tests assert literal markup (toasts, bottom nav, bell, empty states, motion) | Keep those class names and attributes; when a change is necessary, template + test in one commit. |
| Palette "Pages" group depends on `.p-nav a[href]` | Keep the class on the new nav or update `palette.js` `collectPages()` together with the sidebar partial. |
| Query budget on `/dashboard` with more widgets | KPI + activity feed designed as 1–3 statements; share loaded data; measure with `QueryCountTest` after each widget. |
| Stored dashboard layouts reference old widget ids | Alias mapping in `DashboardLayout::merge()` + test. |
| Branding colours configured by admins (`/branding.css`) clash with the new palette | `--ui-accent` falls back to `--brand-primary`; document in `ADMIN_GUIDE.md`; contrast test uses the defaults, the admin settings page shows a warning when the chosen colour fails 4.5:1 against the card colour (small addition to `SettingsController` validation – optional). |
| Collapsed-sidebar flash | Server-rendered `data-sidebar` from the cookie + head boot script. |
| `inert` + `<dialog>` + view transitions interplay on older browsers | Feature-detect (`'inert' in HTMLElement.prototype`, `dialog.showModal`), fall back to `aria-hidden` and non-modal panels as today's modules do. |
| Translation coverage for many new strings | New strings only in `resources/lang/de/ui.php`; run `TranslationCoverageTest` per commit. |
| German texts longer than English break collapsed/compact layouts | Screenshots are taken in `de-DE`; tooltips/badges allow wrapping. |
| Wallet route is new surface | Feature test with ownership/negative cases; reuses existing services only. |

## 10. What must NOT change

Routes and HTTP verbs, form field names and hidden inputs (`gateway`, `action`, `services[]`, `invoices[]`,
`order[]`, `visible[]`, `move`, `return_to`, …), CSRF handling, middleware, permission and ownership checks,
rate limits, settings keys, the mail system, payment verification, the REST API, migrations/data, the §312k pages
and their links, the public status page and help center behaviour, the dashboard preference storage, the
notification/dedupe logic, the live-status protocol, console/CSP extensions, `TranslationCoverageTest` rules,
query budgets, the `nx_theme` cookie semantics, the reduced-motion guarantees, the "no inline script/style" rule.

## 11. Open questions for the owner (answerable only by the product owner)

1. "Settings" in ACCOUNT: new page grouping language/theme/auto-pay/dashboard reset, or drop it (Profile already
   holds language + auto-pay)? The plan assumes a new `/account/settings` only if confirmed; otherwise "Settings"
   maps to `/account/profile` and the entry is labelled "Profile".
2. "Wallet": accept the new `/wallet` page (plan 5.4) or keep "Wallet" = `/invoices#top-up`?
3. Help center and status page: keep them on their public layouts (SEO, visitors) with the sidebar linking out, or
   wrap signed-in views in the app shell (would duplicate templates)? The plan keeps them public.
4. Should the bottom navigation on mobile stay next to the left drawer (plan: yes)?
5. Default brand colours in settings: switch the defaults to the brief's palette (`#7545F5`/`#465BFF`/`#20C8E8`)
   for new installations only (defaults, no migration), or also migrate existing installations?
6. Pages not in the target navigation (Payment methods, Gift cards, Partner program, Order groups): proposed
   placement FINANCES › Payment methods, FINANCES › Gift cards, ACCOUNT › Partner program, top-bar "Order" button –
   confirm.
