# Changes – orders area (billing cycles, cart, bundles, add-ons)

Details: `DOCUMENTATION/ORDERS.md`.

## User-visible changes

* **Several billing cycles per product**: products offer additional cycles (quarterly, every 6 months, annually – the existing vocabulary) with a discount in % (product form → *Additional billing cycles*). Customers choose the cycle on the website cards and configurator and on the order page (price per period and per month, saving, cycle discount). Orders, services, renewal invoices, cancellations, package changes and new resources use the service's cycle. Domains stay yearly. The website shows the previous lowest price (§ 11 PAngV) per cycle.
* **Change the billing cycle for the next term** on the service page (applies with the next renewal; can be taken back).
* **Cart** (`/cart`, icon in the customer top bar): several products with their cycle, options, configuration and add-ons; change and remove items; one coupon for the cart; one order and one invoice at checkout; prices recalculated at checkout and compared with the total the customer confirmed. The product page offers *Add to cart* next to the existing direct order (*Order with obligation to pay*). Guests' website selections (cycle, configuration, domain) are carried through sign-in/registration to the product page.
* **Bundles** (Admin → Sales → Bundles): 2–5 products/categories cheaper together (percent or fixed amount, permanent or first period, validity). The best complete bundle is applied automatically, shown as its own line in the cart; it never stacks with promotions/sales on the same items (applies only when it saves more and then replaces them); group discounts and coupons apply on top.
* **Add-ons** (Admin → Sales → Add-ons): IPv4 address, backup storage, priority support or custom extras with a monthly price (charged per service cycle), setup fee, maximum quantity and the products/categories that offer them. Booked with the order or later on the service page (prorated invoice for the rest of the term), renewed as separate invoice lines, cancelled for the end of the term with e-mail confirmation, ended with their service.
* **Add-ons to set up** (Admin → Services): staff queue for add-ons without an automatic provisioner, failed automatic set-ups and ended add-ons to remove by hand.
* REST API: `POST /api/v1/orders` accepts `billing_cycle`; products list `billing_cycles`.

## Migrations, tables and columns

| Migration | Content |
|---|---|
| `2026_11_30_000021_add_billing_cycles` | `nx_products.billing_cycles` (JSON: cycle → discount bp), `nx_product_price_history.billing_cycle` (NULL = own cycle) + index, `nx_services.next_billing_cycle`, `nx_services.next_recurring_amount` |
| `2026_11_30_000022_create_carts` | `nx_carts` (one per user, coupon code), `nx_cart_items` (product, cycle, options with encrypted secrets, configuration, add-ons – no prices) |
| `2026_11_30_000023_create_bundles` | `nx_bundles` (components JSON, discount type/value/currency, permanent, validity, active); `nx_orders.bundle_id`, `bundle_name`, `bundle_discount`; `nx_order_items.bundle_discount` |
| `2026_11_30_000024_create_addons` | `nx_addons` (catalog), `nx_service_addons` (booked add-ons: status, fulfilment auto/manual, details JSON, quantity, prices, order item / booking invoice (unique), cancellation and removal times); `nx_order_items.addon_id`, `parent_item_id` |

Invoice type `addon` (column `nx_invoices.type`, no schema change) for add-ons booked later.

## Settings

Group *Orders, cart & add-ons* (formerly *Cart & add-ons*; ADMIN_GUIDE.md line "Settings → General → Cart & add-ons" needs the new name) on Admin → Settings → General (`config/settings/orders.php`): `orders.cart_max_items` (20), `orders.cart_retention_days` (30), `orders.first_period_discount_cap_months` (0 = no cap; see below).

## Permissions

No new permissions: bundles and the add-on catalog use `products.view` / `products.manage`, the add-on queue `services.view` / `services.manage` (like the other catalog and service pages).

## Routes (`config/routes/orders.php`)

Customer (`auth`, `verified`): `GET /cart`, `POST /cart/items`, `POST /cart/items/{id}`, `POST /cart/items/{id}/remove`, `POST /cart/coupon`, `POST /cart/checkout`, `POST /services/{id}/addons`, `GET|POST /services/{id}/addons/{addon}/cancel`, `POST /services/{id}/addons/{addon}/cancel/withdraw`, `POST /services/{id}/cycle`, `POST /services/{id}/cycle/withdraw`.
Admin (`staff`): `/admin/bundles[...]`, `/admin/addons[...]` (`products.view`), `/admin/addon-queue`, `POST /admin/addon-queue/{id}/done|removed|retry` (`services.view`, actions `services.manage`).

## Scheduler tasks

* `addons.process` (15 min): ends add-ons at their cancellation date, with a terminated/cancelled service or a refunded booking (→ removal by provisioner or staff); cancels add-on booking invoices unpaid for 14 days.
* `carts.prune` (daily): deletes carts unchanged for `orders.cart_retention_days`.

## Jobs

`addon.provision` (`ProvisionAddonJob`), `addon.deprovision` (`DeprovisionAddonJob`) – idempotent, unique keys; registered in `JobRegistry`. `order.fulfil` (`FulfilOrderJob`) now also creates the add-ons of the order.

## Mail templates

`addon_ready` (add-on set up, with details), `addon_cancelled` (cancellation confirmation with receipt time and end date) – English and German.

## Shared files touched

`config/container.php` (binding of `AddonProvisioners` with the marked spot for the Proxmox IPv4 provisioner), `config/mail_templates.php`, `config/mail_templates_de.php`, `src/Scheduler/Scheduler.php`, `src/Provisioning/JobRegistry.php`, `src/Provisioning/FulfilOrderJob.php`, `src/Controller/Admin/SettingsController.php` (settings group), `src/Controller/Customer/ServiceController.php` (add-on/cycle data for the service page), `src/Controller/Admin/ServiceController.php` + `resources/views/admin/services/show.twig` (list of add-ons), `src/Service/ServiceRepository.php` (writable columns), `src/Service/ServiceChangeService.php` (cycle-aware targets and prices, blocker), `src/Api/OpenApi.php`, `src/Api/Resource.php`, `src/Controller/Api/StoreController.php`, layouts `admin.twig` (navigation), `customer.twig` (cart icon), `base.twig` / `website.twig` (`css/orders.css`), `resources/views/customer/services/show.twig` (include), website partials `_plan*.twig`, `_configurator.twig`, `public/assets/js/website.js` (cycle switch, cycle-aware configurator preview).

## Tested only against fakes

* Automatic add-on fulfilment: `tests/Support/FakeAddonProvisioner.php`. No real add-on provisioner is registered; the Proxmox IPv4 provisioner is to be added by its team at the marked line in `config/container.php`.
* Payments in the tests are recorded with the manual gateway (as in the existing billing tests).

## Limitations

* At most one bundle per order (the best); components are matched greedily; a product can appear only once per bundle (use a category for "two of a kind").
* Fixed coupons reduce one item of a cart (the most expensive eligible one); add-ons get no promotions, sales, bundle or coupon discounts.
* A permanent bundle discount ends at the next renewal after another covered service ended (orders placed from migration `000025` on; older services keep their price). A withdrawn cancellation of the other service does not restore it automatically.
* The cycle switch keeps the service's discounts proportionally (a fixed "forever" coupon is scaled with the cycle length).
* Website "Order" buttons lead to the product page (where options such as the hostname are entered and the item is added to the cart); they do not add to the cart directly.
* Add-on booking invoices get no payment reminders (the reminder task covers order/renewal/upgrade invoices); unpaid ones are cancelled after 14 days.
* A partial refund of an add-on booking keeps the add-on; a full refund ends it (next `addons.process` run).

## Security review fixes (orders and money)

For merging into CHANGELOG / ADMIN_GUIDE / DATABASE; details in `DOCUMENTATION/ORDERS.md`.

### Behaviour changes

* **No negative prices** (critical): the coupon of the first payment is now a share of what the first payment costs after a domain's first-year price and first-period promotions (plus the setup fee), never of the renewal price; every discount is limited so that no line, order or invoice can be negative. Before, a domain renewing at 15.00 with a 1.00 first year and a 50 % coupon gave a −6.50 line (−7.73 invoice) that credit "paid" by adding 7.73 credit. Also: a first-period sale plus a "once" coupon no longer stack to more than the price (10.00, −50 % sale, −50 % coupon = 2.50, before 0). Orders with a negative line/total are refused (`OrderService::calculate()`), invoices with negative lines/totals cannot be created (`InvoiceRepository::create()`, `DomainException`).
* **No payment of totals ≤ 0**: the credit gateway (also under the invoice lock), PayPal and Stripe refuse them, `GatewayRegistry::availableFor()` offers no gateway, `PaymentService::recordPayment()` refuses negative amounts/totals and books 0 only via `free` or a staff manual payment (event `payment.invalid_amount`). Free orders/renewals/add-on bookings are settled as before; a free renewal issued again (add-on cancellation) is settled at once, others by the next run of the renewal task.
* **Add-on cancellation**: taking it back is refused once the term after the end date was invoiced (open *or paid* renewal issued without the add-on).
* **First-period bundles** keep a permanent promotion/sale of their items for the renewals (`promo_bp`/`sale_id` kept); the bundle tops it up in the first period.
* **Add-on quantities**: keys naming the same add-on (`addons[1]`, `addons[01]`) are added up before the maximum is checked (all order paths).
* **Add-ons booked after an early renewal** are charged for the whole time up to the due date (no cap at one period).
* **Double checkout**: the cart row is locked and every ordered item must be deleted in the order transaction; a second checkout of the same items is rolled back (*Your cart has changed in the meantime. Please check it and order again.*).
* **Permanent bundles end with their services**: from the next renewal after another service of the same order and bundle ended (terminated, cancelled, or cancelled up to the start of the period), the renewal price rises by the bundle's part (audit `service.bundle_ended`). Scaled with cycle changes, dropped with package changes.
* **Cap for first-period-only discounts** (new setting, default off).
* Admin texts: the sale, bundle and coupon forms explain that first-period discounts scale with the cycle and point to the cap; the bundle help describes the new bundle rules. The settings group *Cart & add-ons* is now *Orders, cart & add-ons*.

### Migration

`2026_11_30_000025_add_bundle_partners` (additive): `nx_order_items.bundle_id` (bundle covering the item), `nx_order_items.bundle_recurring` (the permanent bundle's part of `recurring_discount`), `nx_services.bundle_discount` (that part of the service's renewal discount; 0 for older services).

### Setting

`orders.first_period_discount_cap_months` (group *Orders, cart & add-ons*, int 0–36, default 0 = no cap): first-period sales/bundles and "once" coupons together take at most this many months of the item's list price per month in the chosen cycle off the first payment.

### Tests

`tests/Feature/OrderSafeguardTest.php` (negative domain/coupon line, credit and gateways vs. totals ≤ 0, free re-issued renewals, coupon after a first-period sale, first-period bundle vs. permanent promotion/sale and renewal amounts, add-on key spellings, double checkout, bundle end incl. cycle change, cap) and three new tests in `tests/Feature/AddonTest.php` (withdrawal after a renewal without the add-on, free re-issued renewal, booking after an early renewal).
