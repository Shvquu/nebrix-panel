# Changes – account & support (redesign phase 5.7–5.9)

For the lead to merge into CHANGELOG / ADMIN_GUIDE / DATABASE; delete afterwards.

## User-visible changes

* **Support tickets** (`/tickets`, `/tickets/create`, `/tickets/{id}`): status chips with counts, subject search, stacked list, conversation view with bubbles, reply composer with attachments at the bottom, rating card, confirmed close.
* **Account pages**: shared sub-navigation (Profile, Settings, Security, Team, Notifications, SSH keys, E-mail settings, Newsletter & reviews, API access, Referral program, Partner program), breadcrumbs and page headers on every page; profile with fieldsets, security with readable device summaries ("Chrome on Windows") and "this device", team member cards, e-mail settings as switch rows, SSH keys / API tokens / referrals / partner with stacked tables and KPI cards, invitation page as a card.
* **New Settings page** `/account/settings`: language, theme preference (light / dark / follow the device – stored in the `nx_theme` cookie, no database column), automatic payment from credit, dashboard reset, links to the e-mail and notification pages. Language and automatic payment are no longer on the profile page (the profile form ignores them unless sent). The page cannot change the e-mail address or the password.
* **Notification center** `/notifications`: unread badge, "Mark all as read" and "E-mail settings" as header actions, list as the generic list component. Help center and status page show **Back to the panel** for signed-in users.
* Confirmations of destructive forms (close ticket, remove team member, delete SSH key, revoke token, disable 2FA, reset dashboard, request payout) use `data-confirm` on the form; with JavaScript a dialog, otherwise `window.confirm`.

## Migrations, tables, columns

None. (The theme preference is a cookie; `users.language` and `users.auto_pay_credit` are reused.)

## Settings, permissions, scheduler tasks, mail templates

None added or changed.

## Routes

* `GET /account/settings`, `POST /account/settings` – `Nebrix\Controller\Customer\SettingsController` (signed-in, verified, CSRF). Audit action `account.settings_updated` (details: language, theme, auto_pay_credit).
* `GET /tickets` now accepts `?status=open|answered|customer_reply|closed` and `?q=<subject search>` (own tickets only).

## New code

* `src/Account/AccountPreferences.php` – language rule + preference update shared by the profile and the settings page.
* `src/Auth/UserAgentSummary.php` – browser / OS / kind summary of a User-Agent string (sessions and sign-in history).
* `src/Controller/Customer/SettingsController.php`.
* `resources/views/account/settings.twig`, `partials/ui/account_nav.twig`, `partials/ui/confirm.twig`, `public/assets/js/ui/confirm.js`, `public/assets/css/account.css`, `resources/lang/de/account.php`.
* Tests: `tests/Feature/Account/{SettingsPageTest,AccountPagesTest}.php`, `tests/Feature/Support/TicketListTest.php`, `tests/Unit/Auth/UserAgentSummaryTest.php`.

## Tested only against fakes

Nothing external is involved; the pages are covered by feature tests against MariaDB. Screenshots were taken with headless Chromium on a demo database (not committed, see `.screenshots/account` and `.screenshots/support` in the worktree).

## Limitations

* Theme preference: "follow the device" deletes the cookie; the choice is per browser, not per account (same behaviour as the top-bar menu).
* The team page edits a member in a `<details>` disclosure (no dropdown menu component).
* Area translation files cannot override keys of `resources/lang/de.php` (first file wins), so the ticket status labels use their own wording ("Waiting for support", "Awaiting our reply").
