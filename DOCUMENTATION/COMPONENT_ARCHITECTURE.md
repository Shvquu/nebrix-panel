# Component architecture of the redesigned customer panel

Target library for phases 2–5 of `REDESIGN_PLAN.md`. Conventions:

* **Twig**: macros in `resources/views/macros/ui.twig` (imported as `{% import 'macros/ui.twig' as ui %}`),
  layout-level partials in `resources/views/partials/ui/`. Existing macros are reused, never duplicated:
  `macros/forms.twig` (`f.*`) for every form control, `macros/empty.twig` (`nxe.state`, `nxe.row`) for empty states,
  `macros/icons.twig` (`i.icon`) for icons, `partials/pagination.twig`, `partials/shell/toasts.twig`,
  `partials/shell/bell.twig`, `partials/shell/palette.twig`, `partials/shell/bottom_nav.twig`.
* **CSS**: one file `public/assets/css/ui.css` (tokens first, then components, then utilities), class prefix
  `ui-` with BEM elements (`ui-card__header`) and state classes `is-*`/`data-*`. Legacy classes that tests assert
  (`nx-toast*`, `nx-empty*`, `nx-skeleton*`, `nx-bottom-*`, `badge badge-*`, `btn`) are kept as aliases in the same
  rule blocks until the tests are migrated.
* **JS**: `public/assets/js/ui/` – `boot.js` (head, sync, < 400 B), `shell.js` (sidebar/drawer/theme), `menu.js`
  (dropdowns), `dialog.js` (modal + confirmation), `tabs.js`, `table.js` (row menus, select-all), `tooltip.js`,
  plus a tiny shared helper `ui/core.js` (`qs`, `jsonAttr`, `postForm` with CSRF, `trapFocus`, `onEscape`) that
  every module loads first. Existing modules keep their files (`shell/palette.js`, `shell/notifications.js`,
  `shell/navigation.js` (toasts + prefetch), `shell/motion.js`, `shell/mobile.js`, `live.js`, `dashboard/*`) and
  are refactored to use `ui/core.js` where they currently duplicate code. All behaviour is attached through
  `data-*` attributes; no inline scripts; every module is an IIFE with feature detection.
* **Theming**: components only use `--ui-*` tokens (see `REDESIGN_PLAN.md` §2.2); never literal colours.
* **Accessibility**: every component lists its roles/keyboard contract below; focus is always visible
  (`:focus-visible { outline: 2px solid var(--ui-focus); outline-offset: 2px }` once, globally); motion only
  via `transform`/`opacity` and disabled under `prefers-reduced-motion: reduce`.
* **Translations**: labels are passed already translated (`'Text'|t`) so `TranslationCoverageTest` finds them;
  macros never translate internally except `macros/forms.twig`, which already does (its callers pass raw English).

---

## ApplicationLayout

* **Twig**: `resources/views/layouts/customer.twig` (and `layouts/admin.twig` with the same partials). Blocks:
  `title`, `styles` (page stylesheets in `<head>`), `scripts`, `breadcrumbs`, `page_header`, `content`.
  Variables a page may set: `{% set breadcrumbs = [{label, href}, …] %}`, `{% set page_title %}`, `{% set page_subtitle %}`.
* **Markup**: `<a class="ui-skip" href="#main">` → `<div class="ui-app" data-shell data-prefetch="on|off">` →
  `{% include 'partials/ui/sidebar.twig' %}` → `<div class="ui-main">` → `{% include 'partials/ui/topbar.twig' %}` →
  `<main class="ui-content p-content" id="main" tabindex="-1">` → toasts → breadcrumbs → page header → content →
  `</main></div>` → bottom nav (customer only) → palette dialog → icon templates.
* **CSS**: `ui.css` "layout": `.ui-app { display:grid; grid-template-columns: var(--ui-sidebar-w) 1fr }`,
  `html[data-sidebar="collapsed"] .ui-app { grid-template-columns: var(--ui-sidebar-collapsed-w) 1fr }`,
  ≤ 1023 px: single column, sidebar fixed off-canvas; `.ui-content { max-width: var(--ui-content-max); padding: var(--ui-space-6) var(--ui-gutter) }`;
  `view-transition-name` for sidebar/topbar/main as today (`shell.css` rules move here).
* **JS**: `ui/boot.js` (sets `data-sidebar` and nothing else), `ui/shell.js`.
* **data contract**: `html[data-theme]` (server), `html[data-sidebar="collapsed"]` (server from cookie `nx_sidebar`, boot script from `localStorage['nx.sidebar']`), `[data-shell][data-prefetch]` (kept for `navigation.js` + `NavigationTest`).
* **A11y**: skip link first in DOM, one `<main>` with `id="main"`, landmarks `aside`/`nav`/`header`/`main`; drawer open → `main` and topbar `inert`.
* **Replaces**: the `.app/.sidebar/.main/.topbar/.content` skeleton in `app.css`; `.p-*` shell rules.

## Sidebar

* **Twig**: `partials/ui/sidebar.twig`, data from `customer_nav()` (`src/Shell/CustomerNavigation.php`; admin: `admin_nav()`).
* **Markup**:
  ```twig
  <aside class="ui-sidebar" id="portal-sidebar" data-sidebar aria-label="{{ 'Main navigation'|t }}">
    <a class="ui-sidebar__brand" href="/dashboard">…logo/mark + name…</a>
    <nav class="ui-nav p-nav" aria-label="{{ 'Menu'|t }}">
      {% for group in nav %}
      <div class="ui-nav__group" role="group" aria-labelledby="nav-{{ group.key }}">
        <div class="ui-nav__label" id="nav-{{ group.key }}">{{ group.label|t }}</div>
        {% for item in group.items %}
        <a class="ui-nav__link{{ item.active ? ' is-active' : '' }}" href="{{ item.href }}"{% if item.active %} aria-current="page"{% endif %} data-tooltip="{{ item.label|t }}">
          {{ i.icon(item.icon) }}<span class="ui-nav__text">{{ item.label|t }}</span>{% if item.badge %}<span class="ui-nav__badge">{{ item.badge }}</span>{% endif %}
        </a>
        {% endfor %}
      </div>
      {% endfor %}
    </nav>
    <div class="ui-sidebar__footer">
      <button type="button" class="ui-sidebar__collapse" data-sidebar-collapse aria-expanded="true" aria-controls="portal-sidebar">{{ i.icon('panel-left') }}<span>{{ 'Collapse menu'|t }}</span></button>
      <a href="/cancel-contract">{{ 'Cancel contracts here'|t }}</a> · <a href="/withdraw-contract">{{ 'Withdraw from contract here'|t }}</a><br>© …
    </div>
  </aside>
  ```
* **CSS**: `.ui-sidebar` (sticky, `background: var(--ui-bg-2)`, border-right `--ui-border`), `.ui-nav__label` (uppercase 11 px, `--ui-text-muted` ≥ 4.5:1), `.ui-nav__link` (40 px high, 10 px radius, icon 20 px, hover `--ui-elevated`, active: accent tint background + accent icon + 2 px left bar), collapsed: text and labels hidden (`visibility`), icons centered, tooltip from `data-tooltip` on hover/focus, footer links hidden except on hover tooltip; ≤ 1023 px: `transform: translateX(-100%)`, `.is-open` slides in, backdrop `.ui-backdrop`.
* **JS**: `ui/shell.js` – `[data-sidebar-collapse]` toggles `html[data-sidebar]`, writes `localStorage` + cookie `nx_sidebar`, updates `aria-expanded`; `[data-sidebar-toggle]` (topbar) opens the drawer on small screens (`inert` main, focus first link, Escape/backdrop close, focus return) – this code is the existing `shell/mobile.js` generalised; the bottom-nav "Menu" (`[data-sheet-toggle]`) calls the same open function.
* **Keyboard**: Tab through links; Escape closes the drawer; collapse button is a real button; tooltip appears on focus; `aria-current="page"` on the active link (palette and `mobile.js` keep using `.p-nav a.is-active`).
* **Replaces**: hand-written `<nav class="p-nav">` in both layouts; `.p-nav*`, `.sidebar*`, `.nx-sheet-*` CSS.

## Topbar

* **Twig**: `partials/ui/topbar.twig` with parameter `area` (`customer`|`admin`).
* **Markup**: `<header class="ui-topbar">` → `[data-sidebar-toggle]` button (`aria-controls="portal-sidebar"`, shown ≤ 1023 px) → search form `.ui-search[data-palette-trigger]` (unchanged attributes: `#portal-search`, `data-palette-placeholder`, `[data-palette-kbd]`) → `.ui-topbar__actions`: cart link `.ui-iconbtn` with `.ui-iconbtn__count` (`cart_count()`), `{% include 'partials/shell/bell.twig' %}`, theme menu (`ui.menu` with `role="menu"` items `menuitemradio` Light/Dark/System, `data-theme-set="light|dark|system"`; the "Dark"/"Light" items also carry `data-theme-toggle` semantics through `ui/shell.js` so the palette command `run: 'theme'` keeps working), profile menu (avatar initials, name, chevron; items: Profile `/account/profile`, Security `/account/security`, Team `/account/team`, Administration `/admin` (`can('admin.access')`), separator, `<form method="post" action="/logout">{{ csrf_field() }}<button role="menuitem">Sign out</button></form>`).
* **CSS**: `.ui-topbar` (64 px, sticky, `--ui-card` background, bottom border), `.ui-iconbtn` (40 px, radius md, replaces `.p-icon-btn`, `.icon-btn`), `.ui-iconbtn__count` (badge like `.nx-bell-badge`).
* **JS**: `ui/menu.js` for both menus; `ui/shell.js` for theme (writes/deletes `nx_theme` cookie exactly as `app.js` does today).
* **Keyboard**: menu buttons `aria-haspopup="menu" aria-expanded`; ArrowDown opens and focuses the first item; Arrow keys cycle; Home/End; Escape closes and returns focus; Tab closes.
* **Replaces**: `.p-topbar`, `.topbar-actions`, `.p-avatar*`, the theme toggle button, the separate logout icon.

## Breadcrumbs

* **Twig**: `ui.breadcrumbs(items)` – `items = [{label, href}, …, {label}]` (last without href).
* **Markup**: `<nav class="ui-crumbs" aria-label="{{ 'Breadcrumb'|t }}"><ol><li><a href>…</a></li><li aria-current="page">…</li></ol></nav>`; separators via CSS `::before` (chevron), not characters.
* **CSS**: `.ui-crumbs` (13 px, muted, truncation of long middle items with `max-width` + ellipsis), hidden on ≤ 767 px except the parent link rendered as "‹ Parent".
* **JS**: none. **Replaces**: "← My services" links inside `.muted` paragraphs.

## PageHeader

* **Twig**: `{% call ui.page_header({title, subtitle, badge, back}) %}…actions…{% endcall %}` (Twig `macro` with `varargs`/caller: actions are passed as a block via `{% set actions %}…{% endset %}` and `ui.page_header({...}, actions)`).
* **Markup**: `<div class="ui-page-header"><div class="ui-page-header__text"><h1 class="ui-page-title">Title <span class="ui-badge">…</span></h1><p class="ui-page-subtitle">…</p></div><div class="ui-page-header__actions">…buttons…</div></div>`.
* **CSS**: flex, wraps on mobile (actions full-width stack), `h1` = `--ui-text-xl` 600, subtitle `--ui-text-2`.
* **Replaces**: `.page-header`, `.p-title`, `.dash-title-row`, `.header-actions`, `.dash-header-actions`.

## KPI Card

* **Twig**: `ui.kpi({label, value, hint, icon, href, tone, trend: {value, label, direction}, count_to, decimals})`.
* **Markup**: `<a|div class="ui-kpi" data-tone="accent|success|warning|danger"><span class="ui-kpi__icon">icon</span><span class="ui-kpi__label">label</span><span class="ui-kpi__value" data-count-to="…">value</span><span class="ui-kpi__hint">hint</span><span class="ui-kpi__trend" data-direction="up|down|flat">▲ +3 %</span></a>`; trend rendered only when passed (real history).
* **CSS**: card surface, icon tile 40 px with tone tint, value `--ui-text-2xl` 700 `tabular-nums`, hover lift for links (reduced motion aware), grid `.ui-kpis` (4 → 2 → 1 columns).
* **JS**: `shell/motion.js` count-up (existing, `[data-count-to]`).
* **A11y**: whole card is the link when `href` is given (one accessible name = label + value); trend has `sr-only` text ("increase"/"decrease").
* **Replaces**: `.p-stat*`, `.stat*`, `.perf-card` (admin dashboard adopts it too).

## Service Card

* **Twig**: `customer/services/_card.twig` (kept; params `card`, `compact`, `bulk`) rewritten on the `.ui-card` base; facts via `customer/services/_macros.twig` `m.copy()`.
* **Markup**: `<article class="ui-card ui-service[ has-cover][ has-color dash-color-*]" data-service-card="{{ id }}" data-search>`: optional cover `<div class="ui-service__cover">`, header (checkbox `.dash-select[data-bulk-item]`, logo/OS tile, title `<h3><a>`, type line, status badge `[data-live-service][data-live-field="status"]`, label button `[data-label-edit]`), shared-by line, tags `.ui-tags`, facts `<dl class="ui-facts">` with copy buttons `.ui-copy[data-copy-value]`, sparkline block `[data-sparkline]` with skeleton, footer (next due, price) and a row action menu (`ui.menu`: Open, Console, Credentials, Labels) on hover/focus.
* **CSS**: `.ui-service` fixed min-height so cards in a row align (`grid-auto-rows: 1fr` on `.ui-service-grid`), `.ui-facts` 2-column definition list, colour top border from `--label` (classes `dash-color-*` kept – `ServiceLabelsTest` asserts them).
* **JS**: existing `dashboard/cards.js`, `sparklines.js`, `labels.js`, `bulk.js` (contracts `data-service-card`, `data-search`, `data-bulk-item`, `data-view-field`, `data-sparkline`, `data-label-edit` unchanged).
* **A11y**: card title is the primary link; copy buttons `aria-label="Copy <label>"`, success announced in the existing `[data-dash-live]` region; sparkline SVG `role="img"` with label.
* **Replaces**: `.dash-card*` CSS, `.p-service*`.

## Status Badge

* **Twig**: `ui.badge(text, tone, {live: bool, dot: bool, size})`; the `status_class` filter keeps producing `badge badge-success badge-live` etc. (tests), and `ui.css` maps `.badge-success` → `data-tone="success"` styling.
* **Markup**: `<span class="ui-badge badge badge-{tone}[ badge-live]" data-tone="success|warning|danger|info|neutral|accent">text</span>`; the pulsing dot (`.badge-live::before`) stays as implemented in `shell.css` (`MotionTest`).
* **CSS**: 12 px 600, pill, tinted background + strong text (≥ 4.5:1 in both themes), `text-transform: none` (no capitalisation – texts are already proper case; remove the need for `.badge-sentence`, keep the class as a no-op alias).
* **JS**: `live.js` swaps `badge-*` classes – unchanged.
* **Replaces**: `.badge*` in `app.css`, `.tab-count`, `.p-tab-count`, `.dash-tag` (tags use `data-tone="neutral"` + `ui-badge--tag`).

## Data Table

* **Twig**: `ui.table_start({caption, sticky, compact})` / `ui.table_end()` or plain markup following the contract; row-action menu via `ui.row_menu(items)`.
* **Markup**: `<div class="ui-table-wrap"><table class="ui-table table" aria-describedby?><caption class="sr-only">…</caption><thead><tr><th scope="col" data-priority="1|2|3" class="is-numeric?">…</th></tr></thead><tbody><tr data-row><td data-label="Column">…</td></tr></tbody></table></div>`; empty rows via `nxe.row(colspan, …)`; bulk column `<th class="ui-table__select"><span class="sr-only">Selection</span></th>`.
* **CSS**: header 12 px uppercase muted on `--ui-bg-2`, row hover `--ui-elevated`, `.is-numeric` right-aligned tabular numbers, `th[data-priority="3"]` hidden ≤ 1023 px and `"2"` hidden ≤ 767 px; ≤ 767 px with `.ui-table--stack` rows become cards (`td::before { content: attr(data-label) }`); `.ui-table-wrap` keeps `overflow-x: auto` + `tabindex="0"` + `role="region" aria-label` so a scrolled table is keyboard-reachable.
* **JS**: `ui/table.js` – select-all checkbox (`[data-bulk-all]` contract from `bulk.js` stays), row action menus (`ui/menu.js`).
* **A11y**: `scope="col"`, caption, numeric alignment, sortable headers (if used) as buttons with `aria-sort`.
* **Replaces**: `.table*`, `.table-wrap`, `.dash-table`, `.dns-records`, `.software-table`.

## Search Dialog

* **Twig**: `partials/shell/palette.twig` (kept; `data-palette`, `data-endpoint`, `data-actions`, `data-fallback`, `data-texts`, `data-user` contract and `CommandPaletteTest` unchanged). Icon `<template>`s move to `partials/ui/icon_templates.twig` (`template[data-icon]`) and `palette.js` looks up `data-icon` first, `data-cp-icon` as fallback.
* **Markup**: unchanged roles (`dialog` + `combobox`/`listbox`/`option`, group `aria-labelledby`, status live region).
* **CSS**: `.cp*` rules move into `ui.css` under the dialog base (`.ui-dialog` + `.ui-dialog--palette`), restyled with tokens.
* **JS**: `shell/palette.js` unchanged behaviour (Ctrl/Cmd+K, `/`, debounce, recents, pick mode).
* **Replaces**: nothing (already the right component); only styling.

## Dropdown Menu

* **Twig**: `ui.menu({id, label, icon, align, items: [{label, href | form: {action}, icon, checked, role}], button_class})` or `{% call ui.menu_button(...) %}custom trigger{% endcall %}`.
* **Markup**: `<div class="ui-menu" data-menu><button type="button" class="…" aria-haspopup="menu" aria-expanded="false" aria-controls="menu-id" data-menu-toggle>…</button><div class="ui-menu__panel" id="menu-id" role="menu" aria-labelledby="…" hidden><a role="menuitem" tabindex="-1" href>…</a><button role="menuitemradio" aria-checked="true" data-theme-set="dark">…</button><hr role="separator"><form method="post" action="/logout">{{ csrf_field() }}<button role="menuitem" tabindex="-1">Sign out</button></form></div></div>`.
* **CSS**: `.ui-menu__panel` (`--ui-elevated`, radius lg, shadow lg, min-width 200 px, `align="end"`), items 36 px with icon, `[aria-checked="true"]` check mark, mobile: panel anchored full-width below the topbar (as `.nx-bell-panel` does).
* **JS**: `ui/menu.js` – click/Enter/Space/ArrowDown open, Arrow/Home/End navigation with roving `tabindex`, type-ahead optional, Escape/outside click/focusout close, focus returns to the trigger; `data-menu-close` on items closes after activation; `notifications.js` panel adopts the same open/close helper (keeps `data-bell*`).
* **Replaces**: ad-hoc `<details>` edit forms on the team page (phase 5), the logout icon button, the theme toggle, `.nx-bell-panel` positioning rules.

## Modal

* **Twig**: `{% call ui.dialog({id, title, size: 'sm|md|lg', close_label}) %}body…{% endcall %}` + `{% set footer %}…{% endset %}` optional.
* **Markup**: `<dialog class="ui-dialog" id="…" aria-labelledby="…-title" data-dialog><form method="dialog" class="ui-dialog__close">…</form><div class="ui-dialog__box"><header class="ui-dialog__head"><h2 id="…-title">…</h2><button type="button" class="ui-iconbtn" data-dialog-close aria-label="Close">…</button></header><div class="ui-dialog__body">…</div><footer class="ui-dialog__foot">…</footer></div></dialog>`; openers: `<button data-dialog-open="id">`.
* **CSS**: `.ui-dialog` (`--ui-elevated`, radius xl, shadow lg, `::backdrop` 55 % `--ui-bg` + blur unless reduced motion/transparency), sizes 420/560/800 px, mobile full-screen sheet; enter/leave animations via `[open]` + `@starting-style` where supported.
* **JS**: `ui/dialog.js` – `showModal()`, Escape (`cancel` event), backdrop click, focus to the first focusable or `[autofocus]`, focus return, scroll lock; feature-detect `showModal` and fall back to non-modal `open` + `inert` behind. The label dialog (`customer/services/_label_dialog.twig`, `dashboard/labels.js`) and the admin `ai-dialog` migrate to this base in phase 5.
* **A11y**: native `dialog` semantics, `aria-labelledby`, close button with name, focus trap is native for `showModal`.
* **Replaces**: `.cp` shell styles, `.dash-dialog*`, `.ai-dialog*`.

## Confirmation Dialog

* **Twig**: one shared instance in the layout: `partials/ui/confirm.twig` (`<dialog class="ui-dialog ui-dialog--confirm" data-confirm-dialog>` with title, message `<p data-confirm-text>`, Cancel + Confirm buttons; confirm button class switches to danger via `data-confirm-tone`).
* **Contract** (implemented, `public/assets/js/ui/confirm.js` is the canonical confirmation for the whole panel): every element with `data-confirm="Question"` is upgraded automatically, **no template changes** are required and the question keeps living in the markup.
  * `<form data-confirm>` – asked on `submit`, whatever submits the form (Enter, any submit button, a button with `formaction`). Once confirmed the form is submitted again with `form.requestSubmit(submitter)` under a `data-confirmed="1"` guard, so `app.js` only applies its double-submission lock and the chosen `formaction`/`name=value` pair is kept.
  * `<button type="submit" data-confirm>` / `<input type="submit" data-confirm>` inside a form – asked on submit with the button's own question (wins over the form's question).
  * `<a href data-confirm>` and `<button type="button" data-confirm>` – asked on `click`; the click is replayed once confirmed, so the link navigates and other click handlers run.
  * Options, read from the element first and then from its form: `data-confirm-title="…"` (heading, default "Please confirm"), `data-confirm-label="…"` (confirm button text, default: the submitter's own text), `data-confirm-tone="danger"` (red confirm button + `role="alertdialog"`; also implied by a `.btn-danger` submitter).
  * Elements added later to the DOM are covered: two document-level listeners (`submit`, `click`) in the capture phase, no per-element binding.
  * Without JavaScript the forms submit and the links navigate directly (server-side actions are idempotent/rate-limited; destructive admin actions keep their separate confirmation pages). Without `<dialog>.showModal()` the module stays out and `app.js` falls back to `window.confirm()` (it checks `window.NebrixConfirm`).
  * The only script API: `window.NebrixConfirm.ask(text, {title, label, tone, opener}) → Promise<boolean>` for modules with a question of their own (e.g. `dashboard/bulk.js` `data-confirm-action`, `layout.js` `data-confirm-reset`, `game-console.js` power buttons). Nothing else is exposed; the dialog's internal hooks are `data-confirm-dialog`, `data-confirm-title`, `data-confirm-text`, `data-confirm-ok`, `data-confirm-cancel` in `partials/ui/confirm.twig`.
* **A11y**: native `showModal()` focus trap and inert page, `role="alertdialog"` for danger tone, `aria-labelledby`/`aria-describedby`, initial focus on Cancel, Escape (`cancel` event), backdrop click and Cancel answer "no", focus returns to the opening element. Tests: `tests/Feature/Shell/ConfirmDialogTest.php`.
* **Replaces**: `window.confirm()` in `app.js`, `bulk.js`, `layout.js`.

## Toast

* **Twig**: `partials/shell/toasts.twig` unchanged (tests assert `nx-toasts`, `nx-toast nx-toast-<type>`, `role`).
* **CSS**: `.nx-toast*` rules move to `ui.css` and use tokens (tone border + icon tile), positioned above the bottom nav via `--nx-bottom-offset` as today.
* **JS**: `shell/navigation.js` toast part stays, exposed as `window.NebrixToast.show(type, text)`; an alias `ui/core.js` `toast()` wraps it for new modules.
* **Replaces**: nothing; alerts (`.alert`) remain for inline page messages only (`.ui-alert` styling with icon, `role="status"`/`"alert"`).

## Empty State

* **Twig**: `macros/empty.twig` unchanged API (`nxe.state`, `nxe.row`); new option `illustration: 'none'` for compact widget use (keeps `nx-empty` class so `EmptyStateTest` passes).
* **CSS**: `empty-states.css` merged into `ui.css` (same class names), illustration colours from tokens, compact variant 1 line + action.
* **Where**: every list/table/widget: services (replacing `.p-empty`), invoices (replacing the `.empty` cell), cart, store (no products), dashboard widgets (compact), KPI zero states are **not** empty states (show 0).

## Skeleton

* **Twig**: `ui.skeleton({lines, icon, width})` renders `.nx-skeleton*` markup (same classes as `palette.js`/`notifications.js` build) + `aria-hidden="true"` and `aria-busy="true"` on the container.
* **CSS**: `.nx-skeleton*` kept (shimmer off with reduced motion – `MotionTest`), extended with `.nx-skeleton--card`, `--kpi`, `--row` sizes.
* **Use**: sparkline area while loading (`sparklines.js` toggles `[data-loading]`), activity feed/finance tabs if ever loaded lazily, palette/bell as today. Full-page skeletons are not needed (server-rendered pages).

## Pagination

* **Twig**: `partials/pagination.twig` unchanged inputs (`page`, `total`, `per_page`); markup adds `rel="prev|next"`, `aria-current="page"` on the current page, "Page X of Y" `sr-only` text, and a `per_page` select when the controller supports it.
* **CSS**: `.pagination` restyled as `.ui-pagination` (both classes on the element), 36 px buttons, numbers hidden on mobile except current ± 1.
* **Replaces**: `.pagination` rules in `app.css`.

## Tabs

* **Twig**: `ui.tabs({id, items: [{key, label, count, href?}], active})` + `ui.tabpanel(id, key)` wrappers. Two modes: **link tabs** (`<nav class="ui-tabs" aria-label><a aria-current="page">`) for server-side filters (status chips, account sub-navigation), and **JS tabs** (`<div class="ui-tabs" role="tablist" data-tabs><button role="tab" id aria-controls aria-selected tabindex>` + `<section role="tabpanel" aria-labelledby hidden>`).
* **CSS**: underline style (default) and segmented style (`.ui-tabs--segmented`, replaces `.p-tabs`/`.p-chips`), count badge `.ui-tabs__count`, horizontal scroll with fade on mobile.
* **JS**: `ui/tabs.js` replaces the `[data-tabs]` block of `app.js`: click + ArrowLeft/Right/Home/End with roving `tabindex`, `hidden` attribute instead of `.hidden` class, remembers the active tab in the URL hash when `data-tabs-hash` is set.
* **Replaces**: `.tabs`, `.p-tabs/.p-tab`, `.server-graphs .tabs .tab`, `[data-tabs]` in `app.js`.

## Filters

* **Twig**: `{% call ui.filters({action, label}) %}{{ f.select(...) }}{{ f.input(...) }}{% endcall %}` – a `<form class="ui-filters" method="get" role="search" aria-label>` grid of `f.*` controls (compact variant), a submit button, a "Reset" link when any filter is active (`query({})`), and optional status chips (`ui.tabs` link mode) above the table.
* **CSS**: `.ui-filters` (flex, wraps; inputs 36 px; on mobile a `<details class="ui-filters__more">` hides secondary filters), `.ui-filters__search` (icon inside the field, replaces `.dash-filter-search`).
* **JS**: `data-autosubmit` on selects (existing `app.js` behaviour, moved to `ui/core.js`), instant client filter `[data-service-search]` stays in `labels.js`.
* **Replaces**: `.filters`, `.filters-inline`, `.dash-filter*`, `.p-chips`.

## Form components

* **Twig**: `macros/forms.twig` extended (same file, same signatures): `f.input`, `f.textarea`, `f.select`, `f.checkbox`, `f.multiselect`, `f.secret`, `f.settings_fields` + new `f.switch(name, label, checked, attrs)` (checkbox styled as a switch, `role="switch"` via `<input type="checkbox" role="switch">`), `f.radio_cards(name, label, options, selected, attrs)` (replaces `.p-cycle-option`, gateway buttons), `f.fieldset(legend)` via `call`, `f.file(name, label, attrs)` (upload with accepted types/size help, used by `customer/tickets/_upload.twig`), `f.actions()` wrapper. Help texts get `id="f-<name>-help"` and inputs `aria-describedby`; errors get `id="f-<name>-error"`, `aria-invalid="true"` and `aria-describedby` includes it; required fields keep the ` *` and get `required`.
* **CSS**: `.ui-field` (= `.form-row`), inputs 40 px, radius md, `--ui-card` background, border `--ui-border-strong`, focus ring token, `.ui-switch`, `.ui-radio-card`, `.ui-input-group` (prefix/suffix such as "€"), `.ui-form-grid` (= `.form-grid`), disabled/readonly states, dark-mode `color-scheme`.
* **JS**: none beyond `data-autosubmit`, range sliders (`app.js` → `ui/core.js`), password reveal (`[data-reveal]`).
* **A11y**: labels always `for`/`id`, help/error association, error summary at the top of a form when the controller flashed `_errors` (`partials/ui/form_errors.twig`, `role="alert"`, links to fields).
* **Replaces**: form rules in `app.css`, `.p-cycle-*`, `.server-template*`, `.dash-swatch*`.

## Tooltip

* **Twig**: attribute `data-tooltip="text"` on any focusable element (sidebar links when collapsed, icon buttons).
* **CSS**: `[data-tooltip]:is(:hover,:focus-visible)::after { content: attr(data-tooltip) }` positioned via `--ui-tooltip-side`; hidden on touch (`@media (hover: none)`), fade only without reduced motion.
* **JS**: `ui/tooltip.js` (optional) mirrors the text into a single `<div role="tooltip" id="ui-tooltip">` and sets `aria-describedby` on focus so screen readers announce it; elements with a visible label (`.ui-nav__text` not hidden) get no tooltip.

## Alerts / inline notices

* **Markup**: `<div class="ui-alert alert alert-{tone}" role="status|alert"><span class="ui-alert__icon">…</span><div class="ui-alert__body"><strong>…</strong> …</div><a class="ui-alert__action">…</a></div>`; keeps `.alert alert-*` aliases for existing templates (service page notices, status banner).
* **CSS**: tone border-left + tint, icon tile, compact variant.

## Lists (activity, notifications, timeline)

* **Twig**: `ui.list_item({icon, title, meta, href, tone, time, unread})` used by the activity feed, the notification center (`.nx-notice*` aliases kept) and the upcoming-payments timeline (`ui-list--timeline` adds the line and dots; replaces `.dash-timeline`, `.timeline`, `.st-timeline`).
* **A11y**: `<ol>`/`<ul>` semantics, `<time datetime>`, unread indicated by text ("New" badge) not colour alone.

---

## Module/file map after phase 5

| Area | Twig | CSS | JS |
|---|---|---|---|
| Tokens, base, components | `macros/ui.twig`, `partials/ui/*` | `ui.css` | `ui/core.js`, `ui/boot.js`, `ui/shell.js`, `ui/menu.js`, `ui/dialog.js`, `ui/confirm.js`, `ui/tabs.js`, `ui/table.js`, `ui/tooltip.js` |
| Shell features (kept) | `partials/shell/*` | (moved into `ui.css`) | `shell/palette.js`, `shell/navigation.js`, `shell/notifications.js`, `shell/motion.js`, `shell/mobile.js` (drawer open/close shared with `ui/shell.js`) |
| Dashboard/services | `customer/dashboard/*`, `customer/services/*` | `dashboard.css` (cards, sparklines, labels, bulk only) | `dashboard/*.js` |
| Page-specific (kept) | as today | `server.css`, `live.css`, `games.css`, `support.css` loaded only by their pages via `block styles` | `live.js`, `server-graphs.js`, `console.js`, `game-*.js`, `support.js` |
| Removed | — | the shell/portal/component sections of `app.css`, `orders.css`, `empty-states.css` (merged) | the sidebar/theme/tabs/confirm parts of `app.js` |

Every component above is used by at least two pages or replaces an existing duplicate; none is introduced
"for later".
