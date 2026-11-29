# Upgrade Guide

This guide covers the migration from the RED-Host panel (the PHP 7 application in this repository's history) to Nebrix 2.0, and future Nebrix updates.

Nebrix 2.0 is a **rewrite**. The legacy application is not updated in place; Nebrix is installed next to it and takes over the customer accounts. Read [AUDIT.md](AUDIT.md) for the reasons.

## Before you start

1. **Rotate all credentials** that were committed to the repository history (see AUDIT.md, findings C-01 to C-03): database password, legacy API/cron keys, Discord webhook, Pterodactyl API key, hCaptcha keys, PayPal account settings. Assume they are known to third parties.
2. **Back up** the legacy database and files. Nebrix never writes to legacy tables, but backups are mandatory before any migration.
3. Plan a maintenance window: during the switch, customers should not place orders in the old panel.
4. Inventory the legacy services (LXC/KVM, TeamSpeak, game servers, webspaces) and the systems they run on.

## What is migrated automatically

`php bin/nebrix legacy:import` imports from the legacy `users` table:

| Legacy | Nebrix |
|---|---|
| e-mail (normalised to lower case), username | e-mail, username (invalid or duplicate usernames are dropped; customers sign in with their e-mail) |
| password (bcrypt) | kept; upgraded to Argon2id at the next successful login. Other hash formats are not imported (the account is reported). |
| state `active` / `pending` / `banned` | `active` / `pending` / `suspended` |
| role `customer` | Customer |
| role `support` / `admin` | Support / **Administrator** (never super administrator), imported **suspended** – review and reactivate each staff account in Admin → Staff, and enable 2FA. |
| first/last name, street + number, postcode, city, country (names such as "Deutschland" → `DE`) | profile and billing address |
| `amount` (prepaid balance) | credit balance, booked in the credit ledger ("Balance imported from RED-Host") |
| `legal_accepted` | acceptance date |

The import is **idempotent** (matched by `nx_users.legacy_id`) and can be re-run; already imported users are skipped and balances are not booked twice. Accounts whose e-mail already exists in Nebrix or whose e-mail is invalid are reported as conflicts and skipped.

### Services, tickets and history (`--only=services,tickets,history`)

| Legacy | Nebrix |
|---|---|
| `vm_servers` (LXC/KVM on `vm_host_nodes`) | LXC / VPS services on the mapped Proxmox integration; node name and VMID (= legacy ID) recorded; root password imported **encrypted** |
| `teamspeaks` | TeamSpeak services on the mapped integration (SID and port) |
| `pterodactyl_servers` | game server services (server ID and identifier) |
| `webspace` | webhosting services on the mapped Plesk integration (subscription ID, domain, FTP access encrypted) |
| state active / suspended (`DISABLED`, `SUSPENDED`) | `active` / `suspended`; deleted and pending services are skipped |
| `price`, `days`, `expire_at` | recurring amount (as gross, tax rate 0), billing cycle (30 → monthly, 90 → quarterly, 180 → every 6 months, 365 → annually, other runtimes → monthly with a warning), next due date |
| `tickets`, `ticket_message` | tickets with messages (HTML removed, staff replies flagged); category as subject prefix; priority mapped |
| `transactions` (successful), `user_transactions` | read-only history on the customer page (`nx_legacy_records`); balances are **not** booked again (the user import already took over the balance) |

Hosts must be mapped explicitly to integrations you created first; unmapped hosts and Venocix servers are reported and skipped. Nothing is changed on the remote systems. Imported services are marked `legacy` so that the provisioners accept the recorded remote IDs (see INTEGRATIONS.md). Create products afterwards for new orders – imported services have no product.

## What is not migrated

* **Invoices**: the legacy panel had none (credit-based billing); renewals of imported services are invoiced by Nebrix from their next due date.
* **Logs, news, cashbox clicks, command presets, software installers**: not taken over.
* **Sessions, support PINs, API keys, cron keys**: obsolete; customers sign in again.
* **Venocix and paysafecard/Boltlayer** integrations: not part of Nebrix 2.0.

## Migration steps

1. Install Nebrix (see [INSTALLATION.md](INSTALLATION.md)) with a new `APP_KEY`. You can use the same database server; Nebrix creates only `nx_` tables.
2. Configure settings, mail, payments, integrations and products.
3. Point the importer at the legacy database. Same database: nothing to configure. Separate database: set `LEGACY_DB_HOST`, `LEGACY_DB_PORT`, `LEGACY_DB_DATABASE`, `LEGACY_DB_USERNAME`, `LEGACY_DB_PASSWORD` in `.env` (a read-only user is sufficient).
4. Dry run and review the report:

```bash
php bin/nebrix legacy:import --dry-run
```

5. Import the accounts:

```bash
php bin/nebrix legacy:import
```

6. Create the integrations (Proxmox per legacy node/cluster, TeamSpeak per legacy host, Pterodactyl, Plesk), note their IDs (Admin → Integrations) and import services, tickets and history – dry run first. Example: legacy Proxmox nodes 1 and 2 belong to integration 3, TeamSpeak host 1 to integration 5:

```bash
php bin/nebrix legacy:import --only=services,tickets,history --proxmox-nodes=1:3,2:3 --teamspeak-hosts=1:5 --pterodactyl=4 --plesk=6 --dry-run
```

```bash
php bin/nebrix legacy:import --only=services,tickets,history --proxmox-nodes=1:3,2:3 --teamspeak-hosts=1:5 --pterodactyl=4 --plesk=6
```

7. Review imported staff accounts in Admin → Staff, reactivate those that should keep access and remove the `LEGACY_DB_*` variables.
8. Check the imported services (Admin → Services, live status), then switch DNS/web server to Nebrix and put the legacy panel offline (do not leave it reachable – it contains the vulnerabilities listed in AUDIT.md).
9. Inform customers: they can sign in with their e-mail and existing password; 2FA can be enabled under Account → Security.

## Updating Nebrix

1. Read [CHANGELOG.md](CHANGELOG.md) for the target version.
2. Back up the database (and keep `APP_KEY`).
3. Enable maintenance mode (Admin → Settings → System) or stop the web container.
4. Update the code and dependencies:

```bash
git pull
```

```bash
composer install --no-dev --optimize-autoloader --classmap-authoritative
```

   Docker: rebuild the image (`docker compose build`) and recreate the containers.

5. Run the migrations:

```bash
php bin/nebrix migrate
```

6. Restart the worker (it also stops itself after `--max-time`) and disable maintenance mode.
7. Check Admin → System for pending migrations and Admin → Jobs for failed jobs.

Migrations are forward-only; to roll back, restore the backup taken in step 2 and the previous code version.

### Updating to marketing, support, server self-service, orders and finance

This update also contains automatic payments with saved methods, team access and the fraud check. There is no new Composer dependency and no new `.env` variable.

1. **Migrations**: `php bin/nebrix migrate` applies `2026_11_30_000021`–`000024` (billing cycles, carts, bundles, add-ons), `000030`–`000032` (marketing), `000040`–`000042` (help center, tickets, notifications), `000050`–`000053` (SSH keys, server templates, snapshots, IP pool reverse DNS and add-on addresses), `000060`–`000064` (finance) and `000070`–`000072` (saved payment methods, team access, fraud review). All are additive; existing products keep their single billing cycle. They grant the new permissions to the built-in roles – Administrator: `content.*`, `newsletter.*`, `help_center.manage`, `canned_responses.manage`, `accounting.export`, `bank.import`, `gift_cards.manage`, `partners.manage`, `finance.settings`; Support: `help_center.manage`, `canned_responses.manage`; Finance: the finance permissions except `finance.settings`. Give custom roles what they need under Admin → Roles.
2. **`public/robots.txt` was removed** – `/robots.txt` is now generated (public website pages, `/status`, published landing pages, blog and newsletter when switched on, link to `/sitemap.xml`). If you had customised the file, `git pull` keeps or conflicts on your copy: delete it, otherwise the web server keeps serving it instead of the generated one. There is no setting for extra rules; rules you need beyond the generated file must be served by your reverse proxy instead (it then replaces the generated file completely).
3. **Docker: new volume `attachments`** (`storage/attachments`, ticket attachments) for app, worker and scheduler – rebuild the image (`docker compose build`), recreate the containers (`docker compose up -d`) and add the volume to your backups. Manual installations: make sure `storage/attachments` is writable for the web/worker user and backed up, and that PHP's `upload_max_filesize`/`post_max_size` fit the attachment limits.
4. **Back up `storage/uploads/marketing`** (blog covers and the social preview image). The shipped `docker-compose.yml` has no volume for it: in Docker the files live in the app container and are lost when it is recreated – mount your own volume there (writable for `www-data`) before you upload images, or copy them out before every rebuild.
5. **Stripe webhook**: add the events `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_method.detached` and `mandate.updated` to the existing endpoint (results of SEPA debits and automatic charges, removed methods and revoked mandates – [PAYMENTS.md](PAYMENTS.md)).
6. **Scheduler and worker**: the new tasks run through the existing `schedule:run` (nothing to add to cron): `billing.auto_pay_saved`, `reviews.invitations`, `newsletter.prune_unconfirmed`, `notifications.staff_discord` (every minute), `status.subscriptions_cleanup`, `addons.process`, `carts.prune`, `accounting.lexoffice_sync`, `partner.commissions`, `tiers.evaluate` ([CONFIGURATION.md](CONFIGURATION.md#scheduler-tasks)). Newsletter batches, Discord messages, snapshots, additional IPv4 addresses and add-ons run as queue jobs – restart the worker after the update.
7. **Proxmox API token**: before you set *Snapshots per server* on a product, grant `VM.Snapshot` and `VM.Snapshot.Rollback` (resource graphs need `VM.Audit`, already part of the recommended role) – [INTEGRATIONS.md](INTEGRATIONS.md#creating-a-least-privilege-token).
8. **On by default after the update**: the public help center at `/help` (empty until you publish articles; linked in the customer area and the website footer), article suggestions, ticket attachments, ticket ratings and status page subscriptions. Switch off what you do not want under Settings → System → *Support & help center* / *Notifications*.
9. **Off until you configure them**: SEO preview image, blog, newsletter and review invitations (Settings → Marketing); e-mail replies to tickets (mail provider webhook, [INTEGRATIONS.md](INTEGRATIONS.md#inbound-e-mail-ticket-replies)), AI assistant, Discord direct messages and staff channel webhook (Settings → System); DNS record management (SKRIME/INWX integration setting); reverse DNS for IP pools (IP pool setting); additional billing cycles (product form), bundles and add-ons (Sales); lexoffice, gift cards, partner program and reseller tiers (Settings → Finance – check the DATEV account settings with your tax advisor before the first export); saved payment methods and the fraud check.
10. **Outbound connections**: if the panel's outbound traffic is restricted, allow `api.lexoffice.io`, `api.anthropic.com` and `discord.com` for the features you enable. Sign outgoing mail with DKIM – mail clients offer the one-click unsubscribe of newsletters and status e-mails only for signed mail.

### Updating to the new customer portal

Migration `2026_11_29_000013_add_portal_features` adds the support PIN column and the table `nx_discord_links` (additive). The customer area gets the new layout automatically; PINs are created when customers first open their dashboard. Discord stays off until it is configured (Settings → System → Discord).

### Updating to coupons and refer a friend

Migration `2026_11_29_000014` adds the tables `nx_coupons`, `nx_coupon_redemptions` and `nx_referrals` and the columns `nx_orders.coupon_id/coupon_code/coupon_discount`, `nx_order_items.recurring_discount`, `nx_users.referral_code/referred_by`. It is additive; existing orders and services keep their prices (`recurring_discount` stays `NULL`, which means "as before").

After pulling the code run, as after every update:

```bash
composer install --no-dev --optimize-autoloader
php bin/nebrix migrate
```

Both features are off until you use them: coupons only apply when you create one, "Refer a friend" has to be switched on in Settings → General.

### Security update (ownership checks, credentials)

* Proxmox: every status read, action, console and package change now checks that the guest still belongs to the service. Guests created by Nebrix carry the line `nebrix-service-<id>` in their notes; guests imported from RED-Host are accepted while their name matches the imported host name. If an imported guest was renamed in Proxmox, its page shows "could not be verified" – add the line `nebrix-service-<service ID>` to the guest's notes (Proxmox → guest → Summary → Notes) once.
* Integrations and SMTP: when you change the address or user of an integration or the SMTP server, enter its password/key again (stored credentials are never sent to a new address).
* Customers can no longer change their country after their first paid invoice; change it for them on the customer page if they move.

### Updating to Pterodactyl 2.x support and the game server configurator

No migration. Existing Pterodactyl integrations detect the panel version automatically. Before you upgrade your Pterodactyl panel to 2.x, update Nebrix first; afterwards egg IDs stay the same and the nest IDs of your game products are simply ignored. Set *Panel version* in the integration if the detection should be skipped.

### Updating to global sales

Run the migration `2026_11_29_000020_create_sales` (additive: table `nx_sales`, column `nx_order_items.sale_id`). Nothing changes until you create a sale under Admin → Sale campaigns.

### Updating to product lines, promotions and slot configurator

Run the migration `2026_11_29_000019_add_website_catalog` (additive): it adds product line and promotion columns, the price history (filled with the current prices as starting point – promotions can show a previous price only from data recorded after the update) and columns for promotions on order items and configuration changes. Sold-out public products now appear on the website with a *Sold out* button instead of being hidden. Existing domain products keep one price; run *Import TLDs* with *Update the price of TLDs that already exist* to set separate registration and transfer prices.

### Updating to the public website, configurator and TLD import

No migration. **After the update `/` shows the public website** instead of leading to the sign-in page. Before you announce it: set imprint, privacy policy and terms URLs (Settings → General), check the texts under Settings → Branding & design → *Public website*, and make sure only products you want to show publicly are visible (public = active, visible, not reserved for a customer group). To keep the old behaviour, switch *Show the public website at the start page* off. `public/robots.txt` now allows search engines on `/`, `/products`, `/about` and `/status` – if you replaced the file, merge the change. The configurator and the TLD import are off until you use them.

### Updating to TeamSpeak over SSH and Redis

New Composer dependency `predis/predis` – run `composer install --no-dev --optimize-autoloader` (Docker: rebuild the image). No migration. Nothing changes until you switch a TeamSpeak integration to *SSH* (enter the host key) or set `SESSION_DRIVER=redis` / `RATE_LIMIT_DRIVER=redis` with `REDIS_URL` ([CONFIGURATION.md](CONFIGURATION.md#redis-optional)); switching the session driver signs everybody out once.

### Updating to SKRIME domains

No migration. Add the integration under Admin → Integrations → *SKRIME (domains)* (start with the sandbox), enter the API key, tick the terms box when you are ready to order, and assign it to your domain products. Existing INWX products are unchanged.

### Updating to security alerts, PayPal token caching and location evidence

Migration `2026_11_29_000018_add_cache_and_location_evidence` adds the table `nx_cache` and the columns `nx_invoices.payment_country` / `location_conflict` (additive; existing invoices keep `NULL`/`0`). Run `php bin/nebrix migrate` after pulling. The new e-mail templates *Sign-in locked after failed attempts* and *Correct password, wrong two-factor code* are active immediately and can be edited under E-mail templates.

### Updating to IPv6 pools and LXC root passwords

No migration. IPv6 pools are created under Admin → IP pools and selected on VPS/LXC products (*IP pool for static IPv6 addresses*); existing products keep SLAAC. LXC root password resets stay off until you configure SSH access to the nodes on the Proxmox integration and install the forced command on every node ([INTEGRATIONS.md](INTEGRATIONS.md#lxc-root-passwords)).

### Updating to Hetzner disk wiping and the server auction

This update adds the Composer dependency `phpseclib/phpseclib` (SSH to rescue systems) and migration `2026_11_29_000017_create_hetzner_wipes` (table `nx_hetzner_wipes`, additive). After pulling:

```bash
composer install --no-dev --optimize-autoloader
```

```bash
php bin/nebrix migrate
```

Docker: rebuild the image. Nothing changes until you switch on *Wipe disks of returned servers automatically* on a Hetzner integration or create a product in the auction mode. Servers that already wait under `nebrix-wipe-<number>` are not wiped by themselves: use *Queue waiting servers* on the integration page after switching the option on. The scheduler needs outbound SSH (TCP 22) to your Hetzner servers.

### Updating to the status page

Migration `2026_11_29_000016_create_status_page` adds the status page tables and grants the new permission `status.manage` to the built-in Administrator and Support roles (custom roles: Admin → Roles). The page `/status` is public right away; add components under *Status page* in the admin area.

### Updating to upgrades and downgrades

Migration `2026_11_29_000015_add_service_changes` adds `nx_products.upgrade_group` and the table `nx_service_changes` (additive). Run `composer install --no-dev --optimize-autoloader` and `php bin/nebrix migrate` after pulling. Nothing changes until you give products an upgrade group (Admin → Products). For Proxmox the API token needs `VM.Config.CPU`, `VM.Config.Memory`, `VM.Config.Disk` and `VM.Config.Network` (already required for provisioning).

### Updating to the billing, contract and backup features

This update adds five additive migrations (auto-payment and reminders, e-mail templates per language, cancellations, tax fields, invoice documents) and the Composer package `dompdf/dompdf` (installed by `composer install`; Docker: rebuild the image). No existing data is changed or removed; customised e-mail templates are assigned to the default language.

After `php bin/nebrix migrate`:

1. **Docker**: the compose file has a new volume `invoices` for app, worker and scheduler – recreate the containers (`docker compose up -d`). Manual installations: make `storage/invoices` (or `INVOICE_ARCHIVE_PATH`) writable and add it to the backup.
2. **Settings → General → Invoice details**: seller address, VAT ID or tax number, bank account, contact person, footer. Do this **before** the first invoice document is downloaded or e-mailed: documents are archived unchanged when they are first created, so a document created with incomplete data keeps it. The admin dashboard shows a warning while details are missing.
3. **Settings → General → Taxes**: check the defaults (home country `DE`, reverse charge on, OSS off, small business off) with your tax advisor. If you are a small business (§ 19 UStG), switch it on **before** new invoices are created.
4. **Settings → Billing**: automatic payment from credit is enabled globally, but customers who existed before this update keep paying manually until they tick the option in their profile (new customers start with it on). Payment reminders are sent 3 days before and 1 day after the due date – change `billing.reminder_offsets` or clear it if you do not want reminders yet.
5. **E-mail templates**: review the German versions of your customised templates (Admin → E-mail templates → language *Deutsch*).
6. **Products**: set *Backup storage* and *Backups per server* on Proxmox products to offer backups (and grant the token `VM.Backup`, see INTEGRATIONS.md).
7. Invoices created before this update get their PDF/XML archived on the first download, with the seller and tax data configured at that time; their stored amounts and tax are not changed. Customers whose VAT ID was entered before the update are checked by the daily VIES task (until then they pay VAT).

## PHP versions

Nebrix 2.0 supports PHP 8.3 and 8.4 (the Docker image uses 8.4). `composer.json` pins the platform to PHP 8.3 so the lock file installs on both versions.

## Updating to live status, game console and mod installer

* Run the migrations (`2026_11_30_000120`–`000123`).
* Optional: add a **client API key of an admin account** to the Pterodactyl integration to enable the live game console and the mod installer; the console proxy (`console:proxy`) must run and reach Wings.
* PHP-FPM: each open live-status stream holds a worker for up to 25 seconds; size `pm.max_children` accordingly or switch the stream off (Settings → System → Live status) to use polling.

## Updating to the performance release

* Run the migrations (`2026_11_30_000130`–`000132`) and rebuild the Docker image (GD with WebP/AVIF, Brotli, Apache `performance.conf`).
* Optional `.env` setting `CACHE_DRIVER` (`auto` = APCu if installed, otherwise the database; also `redis`, `database`, `none`).
* The scheduler must run as the web server user so that generated image variants are readable.
* Existing images get their variants from the scheduler task `media.variants`.
