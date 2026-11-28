# Changes: fixes of the security review (server self-service, fraud check)

Details: [DOCUMENTATION/SERVER_FEATURES.md](DOCUMENTATION/SERVER_FEATURES.md) (snapshots, DNS, reverse DNS), [DOCUMENTATION/ADMIN_GUIDE.md](DOCUMENTATION/ADMIN_GUIDE.md#fraud-check) (fraud check, already updated), [DOCUMENTATION/SECURITY.md](DOCUMENTATION/SECURITY.md) (already updated).

## User-visible changes

* **Snapshot rollbacks reconcile the server configuration** (HIGH): Proxmox restores the guest configuration of the snapshot; the rollback no longer starts the guest itself. Afterwards the panel re-applies the current package (CPU, memory, swap, network rate, disk grown if smaller) and makes the network interfaces match the addresses assigned in `nx_ip_addresses` (re-creates missing additional interfaces, removes interfaces with pool addresses that are no longer the server's), then starts the guest again if it was running. If this fails, the guest stays stopped, the task is flagged and staff see it under **Server tools** on the admin service page with **Check and correct the configuration**; start/reboot, the start of an unsuspension and new snapshot tasks are refused until then. Backup restores run the same reconciliation (provisioning step `restore_reconcile`) before the guest is started.
* **Snapshots older than a package change or an additional-address removal cannot be restored** (marked on the event; shown as "Cannot be restored" on the customer page; rollback requests are refused).
* **Team members are bound by the owner's customer group** (MEDIUM): snapshots, reverse DNS and DNS records check the group of the service owner (like the service actions).
* **Gift card purchases are fraud-checked** (MEDIUM): with `fraud.enabled`, a paid gift card purchase at/above the review score gets no code; it is listed in **Orders → Order review** below the held orders (approve → code issued and e-mailed; reject → never issued, staff refund). New mail template `gift_card_review` to the buyer.
* **New order rules**: paid with credit funded within 7 days by a top-up from another payment country or by a redeemed gift card (+25, `credit_recently_funded`); account younger than 7 days paying with credit from a top-up/gift card (+15, `new_account_credit_payment`). "Many orders" and "earlier rejected" now count gift card purchases too. Renewals, upgrades and add-on invoices are documented as not assessed.
* **Rate limits and short caches** (LOW) on `GET /services/{id}/dns`, `/rdns`, `/snapshots`: 60 views per 10 minutes and user (429 beyond); DNS zone (60 s), snapshot list (60 s) and Robot server data (120 s) cached in `nx_cache` for the page; changes read live and drop the caches.
* **PTR records of released pool addresses are removed** (LOW): queued job when an address of a Robot-linked pool is released (skipped if the address was assigned again); PTR cache keyed by service + address.

## Migrations

| Migration | Content |
|---|---|
| `2026_11_30_000054_add_snapshot_rollback_review` | `nx_server_snapshot_tasks`: `phase` (rollback, stop, reconciled), `restart`, `needs_review`, `reviewed_by` (FK users), `reviewed_at`, index (`service_id`, `needs_review`) |
| `2026_11_30_000073_add_invoice_fraud_review` | `nx_invoices`: `fraud_score`, `fraud_status` (gift cards: clear/review/approved/rejected), `fraud_reasons`, `fraud_checked_at`, `fraud_reviewed_by`, `fraud_reviewed_at`, index (`fraud_status`) |

Additive only. Service remote state gains `snapshot_locks` (list of `name@snaptime`) and `snapshot_barrier` (Unix time).

## Settings / permissions

No new settings or permissions. Help texts of `fraud.enabled` and `fraud.review_score` (points table) updated. Recheck of a flagged rollback: `services.manage`; gift card decisions: `orders.manage` (viewing: `orders.view`).

## Routes

* `POST /admin/services/{id}/snapshots/{task}/recheck` (`config/routes/server.php`)
* `POST /admin/orders/review/gift-cards/{id}/approve`, `…/reject` (`config/routes/core.php`)

## Queue jobs / scheduler / mail

Job `service.rdns_cleanup` (`Nebrix\Server\ReverseDns\ReverseDnsCleanupJob`, registered in `JobRegistry`). No scheduler tasks. Mail template `gift_card_review` (en/de). Audit actions: `service.snapshot_rollback_review`, `service.snapshot_rollback_checked`, `service.rdns_released`, `gift_card.fraud_approved`, `gift_card.fraud_rejected`.

## Shared files touched

`src/Provisioning/{ProxmoxProvisioner,JobRegistry}.php`, `src/Integration/Proxmox/ProxmoxIpv4Addon.php`, `src/Network/IpPoolService.php`, `src/Billing/{FraudCheck,InvoiceService}.php`, `src/Domain/Dns/DnsZoneService.php`, `src/Controller/Customer/{ServerController,DnsController}.php`, `src/Controller/Admin/{ServerController,FraudReviewController}.php`, `config/routes/{server,core}.php`, `config/settings/core.php`, `config/mail_templates{,_de}.php`, `resources/lang/de/{server,core}.php`, templates `admin/services/_server_features.twig`, `admin/fraud/index.twig`, `customer/services/snapshots.twig`; `DOCUMENTATION/{ADMIN_GUIDE,SECURITY,SERVER_FEATURES}.md`; test fakes `tests/Support/{FakeProxmox,FakeRobot}.php`.

## Tested only against fakes

Proxmox (rollback restores the snapshot configuration and leaves the guest stopped – modelled in `FakeProxmox`; config updates, power), Hetzner Robot (`GET/DELETE /rdns`, `/server/{n}`), SKRIME (zone reads), payments (recorded through `PaymentService`).

## Limitations

* The time barrier compares Proxmox snapshot times with the panel clock (fallback when the snapshot listing fails): keep node clocks in sync.
* The reconciliation leaves interfaces without pool addresses alone (manual NICs) and refuses to touch a main interface carrying another service's pool address (staff fix it in Proxmox, then re-check).
* Gift card purchases have no IP address of their own: the IP rules apply to orders only.
