# Orders: billing cycles, cart, bundles and add-ons

This document describes how Nebrix prices and places orders with several billing cycles per product, the cart, bundles and add-ons. All prices are calculated on the server in integer minor units (`Nebrix\Billing\Money`); the browser only previews them.

## Billing cycles

### Model

* `nx_products.billing_cycle` stays the product's **own (default) cycle**; `nx_products.price` is the price of one period of it. Existing products and code keep working unchanged.
* `nx_products.billing_cycles` (JSON, nullable) lists the **additional cycles** with a discount in basis points, e.g. `{"quarterly": 500, "annually": 1500}`. The vocabulary is the existing one: `monthly`, `quarterly`, `semiannually`, `annually` (`one_time` has no other cycles).
* Price of a period in another cycle: the product price scaled to the length of the cycle (rounded half up to minor units) less the cycle discount – `ProductPricing::cyclePrice()`. Example: 10.00 per month, annually −15 % → 120.00 − 18.00 = **102.00 per year**.
* Configurator products: the configured price (product price + steps × step price, per period of the own cycle) is scaled the same way.
* **Domains** and one-time products always have their single cycle (domains are yearly; their first-year registration/transfer prices are unchanged).

**Why a discount and not a price override per cycle?** A discount keeps one source price: configurator step prices, promotions, sales, customer-group discounts and coupons (all percentages) apply consistently to every cycle, the price history stays meaningful and a price change of the product updates all cycles at once. A cycle can never accidentally cost more per month than the default (discount 0–90 %); use the shortest cycle as the product cycle if longer ones should be cheaper.

Admins configure the cycles in the product form (*Additional billing cycles*: tick a cycle, enter its discount in %). The product's own cycle is always offered without discount.

### Where the cycle is used

| Step | Behaviour |
|---|---|
| Store / website | The customer chooses the cycle (radio cards on the order page, a select on the website cards and the configurator). Per cycle: price per period, price per month, saving against the own cycle, cycle discount. Without JavaScript the order page calculates the chosen cycle on the server (GET form). |
| Order item | `nx_order_items.billing_cycle` = chosen cycle, `unit_price` = price of one period of it. A cycle the product does not offer is refused (`This billing cycle is not available for this product.`). |
| Service | `nx_services.billing_cycle`, `recurring_amount` per period of that cycle, `next_due_at` advanced by the cycle. |
| Renewal invoices | One period of the service cycle (`InvoiceService::createRenewal()`), plus add-on lines. |
| Cancellation | Effective at the end of the paid term (`next_due_at`), i.e. of the service's cycle. |
| Up/downgrades | Targets must offer the service's cycle; the new price is the target's price in that cycle; proration uses the length of the service's cycle. |
| New resources (configurator) | Priced in the service's cycle; refused when the product no longer offers that cycle. |
| REST API | `POST /api/v1/orders` takes an optional `billing_cycle`; products list `billing_cycles`. |

### Changing the cycle for the next term

On the service page the customer can choose another cycle of the product for the **next term** (`POST /services/{id}/cycle`, take back: `/cycle/withdraw`). Nothing changes in the paid term: `nx_services.next_billing_cycle` and `next_recurring_amount` are stored and applied when the next renewal invoice is issued (inside the renewal transaction with the service row locked). Add-on amounts are scaled to the length of the new cycle at the same moment.

New price = current renewal price × list price of the new cycle ÷ list price of the current cycle. All percentage discounts the service has (promotion, sale, bundle, customer group, percentage coupon) therefore carry over exactly, the cycle discount applies and nothing is counted twice; a fixed "forever" coupon is scaled with the cycle length.

Blocked while the service is not active, cancelled, the next term is already invoiced, or a package change is open; package changes are blocked while a cycle change is pending.

### Price history (§ 11 PAngV)

`nx_product_price_history` keeps the product price (`billing_cycle IS NULL`) as before and, additionally, the list price of each additional cycle (`billing_cycle = 'annually'` …) whenever it changes (product price, cycle discount, new cycle). `ProductRepository::lowestPriceBefore($id, $moment, 30, $cycle)` returns the lowest price of a cycle in the 30 days before a promotion started; the website shows it per cycle as "instead of". Single-cycle products record exactly what they recorded before.

## Order of discounts (no double-dipping)

Per order line, each discount is calculated once, in this order (`OrderService::calculate()`; the order page uses the same steps in `quote()`):

1. **List price** of the chosen cycle (configured price for the configurator; domains: renewal price).
2. **Promotion or global sale** – the higher one (they never add up); a first-period sale tops a permanent promotion up to its own percentage for the first period only. **Or a bundle** when it saves more (see below): a permanent bundle replaces the promotions in every period, a first-period bundle only in the first period.
3. **Customer-group discount** on the price after the discounts of every period (permanent promotion, permanent sale or permanent bundle).
4. **Domain first year**: a domain's own first-year price (registration/transfer) instead of the renewal price after 2–3 – a lower one is the *first year discount*, a higher one is charged once like a setup fee. First-period sales do not add to it, and such domains take part in no bundle.
5. **First-period-only discount** (first-period sale or bundle): at most what is left of the first payment after 2–4, and at most the optional cap (`orders.first_period_discount_cap_months`, see below).
6. **Coupon** of the first payment: a share (percentage) of what the first payment costs after 2–5 plus the setup fee – never of the renewal price – and never more than that (fixed amounts are limited the same way). A "forever" coupon is a share of the renewal price after 2–3 on every renewal. A "once" coupon counts towards the first-period cap.

Example: a domain renewing at 15.00 with a first-year price of 1.00 and a 50 % coupon costs **0.50** net in the first year (50 % of 1.00) and 15.00 on renewal. Example: 10.00 per month, a first-period sale of 50 % and a 50 % "once" coupon cost **2.50** (10.00 − 5.00 − 50 % of the remaining 5.00), not 0.

Every step is limited so that no line, no order total and no invoice can become negative. As a last line of defence `OrderService::calculate()` refuses an order with a negative line or total (*The price of this order could not be calculated. Please contact our support.*), `InvoiceRepository::create()` (used by `InvoiceService` for every invoice) refuses invoices with negative lines or totals (`DomainException`), and no payment path accepts a total of 0 or less (see *Security notes*).

Add-ons: monthly price × months of the cycle − customer-group discount (no promotions, sales, bundles or coupons).

### Cap for first-period-only discounts (`orders.first_period_discount_cap_months`)

First-period sales and bundles and "once" coupons are percentages of the **first billing period**, so they grow with the cycle the customer chooses: 50 % off the first period is 50 % of one month when paying monthly but 50 % of a whole year when paying annually. This is intended (the customer pays the year in advance), but a first-period campaign then costs twelve times as much on annual orders.

The setting *Cap first-period discounts at … months* (Admin → Settings → General → *Orders, cart & add-ons*, default **0 = no cap**) is a safeguard that does not depend on the individual product, sale, bundle or coupon: with a value above 0, the first-period-only discounts of an item together take at most that many months of the item's **list price per month in the chosen cycle** (list price of the cycle ÷ months of the cycle, rounded) off the first payment. The first-period sale or bundle is capped first; the "once" coupon gets what is left of the cap.

Example with a cap of 1 month: 10.00 per month, annually −15 % = 102.00 per year, first-period sale 50 %: monthly orders get 5.00 off (below the cap of 10.00), annual orders get **8.50** off (one month of 102.00 ÷ 12) instead of 51.00; a "once" coupon on top adds nothing on the annual order because the cap is used up.

Not capped: permanent promotions, permanent sales and permanent bundles, customer-group discounts, "forever" coupons (also in the first payment), a domain's own first-year price (a price, not a percentage – domains have a single yearly cycle), one-time products. The cart, the order page, the order and the website (product cards per cycle, configurator preview via `data-cap-months`) use the same calculation, so no page shows a lower first price than the order charges; the advertised percentage of a sale stays the sale's percentage ("up to"). The sale, bundle and coupon forms point to the setting in their help text.

## Cart

* One cart per signed-in customer (`nx_carts`, `nx_cart_items`): product, cycle, order options as entered (secret options such as a transfer auth code encrypted with `APP_KEY`), configurator values, add-ons. **Prices are never stored in the cart.**
* Items are added from the product page (*Add to cart*), changed (*Change* → product page in edit mode, `POST /cart/items/{id}`) and removed. Every item is validated like an order when it is added or changed (options, configurator range, cycle, add-ons, the provisioner's order precheck). The cart page validates again (without the prechecks) and marks items that cannot be ordered (sold out, product no longer available, …).
* **Guests** choose product, cycle and configuration on the website; the order links/forms lead to `/store/{slug}?cycle=…&…`, and the existing "intended URL" logic carries these values through registration and sign-in to the product page, where the item is added to the cart.
* "Buy now" (*Order with obligation to pay* on the product page, `POST /store/{slug}`) still places a one-item order directly.
* **Checkout** (`POST /cart/checkout`): one order with all items and add-ons, one invoice, one coupon. In the transaction: the customer row is locked first (serializes the customer's orders, coupon limits), then all products in ID order (`SELECT … FOR UPDATE`), availability and cycles are checked, stock is checked for all items together and only then taken; every price is calculated again from the locked rows and the coupon row is locked and checked again. The customer confirms the total shown (hidden field); when the recalculated total differs, the order is refused with *The prices in your cart have changed* and the cart shows the new total – client prices are never used. Any failure leaves no order, no stock change and no coupon use. The ordered items are removed from the cart in the same transaction: the cart row is locked and **every ordered item must still be there** (number of deleted rows) – a second checkout of the same items (double click, two tabs; serialised by the customer row lock) finds them gone and is rolled back as a whole with *Your cart has changed in the meantime. Please check it and order again.*, so the same cart is never ordered twice.
* **Coupon on cart level**: the existing rules (validity, total and per-customer limits, new customers only, product list, currency). A percentage coupon reduces every item it is valid for; a fixed amount reduces one item – the most expensive one it is valid for – once per order. One redemption per order.
* Limits: at most `orders.cart_max_items` items; adding/changing items 60/hour, coupon checks 20/hour and orders 10/hour per customer; abandoned carts are deleted after `orders.cart_retention_days`.
* **Pages** (redesign phase 5.10, `customer/store/index.twig`, `store/order.twig`, `cart/index.twig`; styles in `public/assets/css/store.css`, loaded by these pages and the package-change page only): the store shows the product groups as a segmented filter bar (`/store?group=…`, the search stays a GET form with `search`), the game grid and equal-height product cards; the product page keeps the GET forms of the configurator, cycle and coupon preview and the POST form (`/store/{slug}`, `formaction="/cart/items"` for *Add to cart*) with an order summary that stays visible beside the form on desktop; the cart lists the items as cards with the coupon form and the checkout summary (hidden `total`, `accept_terms`) in a sticky aside. All field names and the server-side price calculation are unchanged.

## Bundles

Admin → Sales → *Bundles* (`products.view`, changes `products.manage`, audit-logged): name, description, 2–5 components (products and/or categories – each needs its own cart item, e.g. "Domain" twice = two domains), discount (percent 1–90 % of the list prices of the covered items, or a fixed amount in one currency split over them in proportion to their prices, the rounding rest on the most expensive item), permanent (every renewal of the covered services) or first billing period only, validity period, active flag.

* Applied automatically at checkout (and shown in the cart) when the cart contains a complete running bundle. At most **one bundle per order**: the one that saves the customer the most. Components are matched greedily (product components first, then categories, each with the item that gains the most).
* **No stacking with promotions or sales**: a bundle is only applied when its discount (in the first period) is higher than the promotions/sales of the items it covers. This is the existing rule "promotions and sales never add up – the higher one applies", extended to bundles. Customer-group discounts and coupons apply on top, as they do on top of promotions. Domains with their own first-year price and add-ons are not part of bundles.
  * A **permanent** bundle then replaces the promotions/sales of its items in every period (`promo_bp` and `sale_id` stay empty).
  * A **first-period** bundle replaces first-period promotions only: a **permanent promotion or permanent sale of an item stays for the renewals** (`promo_bp`/`sale_id` are kept and `recurring_discount` contains it), and in the first period the bundle tops it up to the bundle's share – like a first-period sale tops up a permanent promotion. Example: a server at 100.00 with a 30 % promotion and a TeamSpeak server at 10.00 in a 40 % first-period bundle cost 60.00 + 6.00 in the first period and renew at 70.00 and 10.00 (the server keeps its promotion).
* **A permanent bundle lasts as long as its services.** When a service covered by a permanent bundle ends – terminated, cancelled, or cancelled for a date up to the start of the next period of another service of the bundle – the other services of the same order and bundle lose the bundle's part of their renewal discount **from their next renewal invoice on** (`InvoiceService::createRenewal()`, inside the renewal transaction with the service row locked; audit log `service.bundle_ended`). The renewal price rises by exactly the bundle's part, so the customer-group discount and a "forever" coupon are then those of the price without the bundle; all other discounts stay. The bundle's part is computed when the order is placed (`nx_order_items.bundle_recurring`), carried to the service (`nx_services.bundle_discount`), scaled with a change of the billing cycle and dropped with a package change (the new package's price has no bundle discount). Services of orders placed before this rule keep their price (no bundle part was recorded). If the other service's cancellation is withdrawn after the renewal was issued, the discount is not restored automatically; staff can adjust the renewal price.
* Stored: `nx_orders.bundle_id`, `bundle_name`, `bundle_discount`; per item `nx_order_items.bundle_discount` (part of `discount`, and of `recurring_discount` for permanent bundles), `nx_order_items.bundle_id` (the items covered by the bundle, i.e. which services share it) and `bundle_recurring` (the bundle's part of `recurring_discount`); per service `nx_services.bundle_discount`.
* The cart and the order show the bundle as its own line. On the **invoice** the bundle share is included in the lines of the covered items (their description names the bundle) instead of a negative line: EN 16931/XRechnung does not allow negative item prices (BR-27), and the tax stays exact per line.

## Add-ons

### Catalog

Admin → Sales → *Add-ons* (`products.view`, changes `products.manage`, audit-logged): name, description, kind (`ipv4`, `backup_storage`, `priority_support`, `custom`), net price per month and unit, setup fee per unit, currency, tax rate, maximum quantity per service, the products and/or categories that offer it, sort order, active flag. Booked add-ons keep the price they were booked with.

### Booking

* **With the order** (product page, cart, "buy now"): per item `addons[ID] = quantity`. Keys are normalised to the add-on ID, and the quantities of keys naming the same add-on (`addons[1]`, `addons[01]`, `addons[001]`) are added up before the maximum quantity is checked (`OrderService::validateAddons()`, used by every order path). Each add-on becomes its own order item (`product_id` NULL, `addon_id`, `parent_item_id`) and invoice line: monthly price × quantity × months of the cycle, plus setup fee × quantity, less the customer-group discount. After the paid order is fulfilled (`order.fulfil` job, after the services are created) one `nx_service_addons` row per add-on item is created (unique `order_item_id`, idempotent).
* **Later** on the service page (`POST /services/{id}/addons`, confirmation "with costs" required, 10/hour): a prorated invoice of type `addon` for the rest of the paid term (`price per period × remaining time ÷ length of the period ending at the due date`, like package changes) plus the setup fee. The remaining time is not capped at one period: after a renewal paid early the paid term reaches up to one period plus the renewal notice days ahead, and all of it is charged. The service row is locked during the booking. Not possible while the service is not active, cancelled, or the next term is already invoiced (open renewal). A renewal issued while a booking invoice is unpaid withdraws the booking (cancels its invoice), so a booking at the old period can never be carried into the next term; unpaid booking invoices are cancelled after 14 days.
* Free bookings (price 0) are settled at once like free orders.

### Fulfilment

After a verified payment (`InvoiceService::markPaid()` inside the payment transaction, or the order fulfilment) the add-on is `pending` and the job `addon.provision` runs:

* `Nebrix\Service\Addon\AddonProvisioners` (bound in `config/container.php`) holds `Nebrix\Service\Addon\AddonProvisioner` implementations; the first whose `supports($kind, $service)` is true sets the add-on up (`provision()` returns the details shown to the customer, e.g. the address). The job waits (retry in 5 minutes) while the service itself is still being set up. Provisioners must be idempotent.
* Registered: `Nebrix\Integration\Proxmox\ProxmoxIpv4Addon` for the kind `ipv4` (VPS/LXC services whose product has an IPv4 pool – see [SERVER_FEATURES.md](SERVER_FEATURES.md#additional-ipv4-addresses)). Further provisioners are added to the list in `config/container.php`.
* Kinds without a supporting provisioner, and add-ons whose automatic set-up failed after all attempts, appear in Admin → Services → **Add-ons to set up** (`services.view`; actions need `services.manage`, audit-logged): *Mark as set up* (optional details for the customer), *Retry automatic set-up* (failed ones), *Mark as removed* (ended ones).
* The customer gets the e-mail `addon_ready` when the add-on is set up.

### Renewal, cycle change, cancellation, end

* Renewal invoices contain every add-on that is set up (or waiting for staff) and not cancelled before the period as a **separate line** with its own tax rate and the same period as the service line.
* Cancellation (§ 312k-style, like services): *Cancel* on the service page → confirmation page → confirmed cancellation for the **end of the paid term**; the e-mail `addon_cancelled` confirms it immediately with the receipt time and the end date. An open renewal that already contains the add-on is issued again without it (one that then costs nothing is settled as free at once). An unpaid booking is withdrawn instead (its invoice is cancelled).
* The cancellation can be taken back on the service page until its end date **as long as the term after the end date has not been invoiced**. Once a renewal for that term exists – open or already paid – it was issued without the add-on, so taking the cancellation back is refused (*The next term has already been invoiced. Please book the add-on again after the renewal.*): the add-on ends at its date and can be booked again. Otherwise the add-on would stay for a term nobody paid for.
* The scheduler task `addons.process` ends add-ons whose cancellation date is reached, whose service was terminated/cancelled or whose booking invoice was fully refunded: set-up add-ons go to `removing` (automatic ones are removed by `deprovision()` in the job `addon.deprovision`, manual ones by staff), ones that were never set up are closed.
* A suspended service suspends its add-ons: `AddonService::hasActive()` is false while the service is not active (no remote action for add-ons).

Statuses (`nx_service_addons.status`): `pending_payment` → `pending` → `active` (or `failed` → staff) → `removing` → `removed`; `cancelled` = never paid.

### `AddonService::hasActive(int $userId, string $kind): bool`

True when the customer has an active add-on of the kind on an active service of their own whose cancellation date has not passed – e.g. `hasActive($user->id, 'priority_support')` for ticket priority.

## Security notes

* Prices, discounts, stock, cycles and add-ons are always calculated on the server from database rows; request fields such as `price`, `unit_price` or `setup_fee` are ignored, and the checkout compares the recalculated total with the confirmed one.
* Cart items, service add-ons and services are looked up scoped to the signed-in customer (other IDs answer 404); customer groups without "manage services" cannot book, cancel or change cycles (403).
* Money changes run in transactions with row locks (customer, products in ID order, coupon, cart, service, add-on rows); jobs use unique keys and are idempotent.
* No negative amounts: every discount is limited per line (see *Order of discounts*); orders with a negative line or total are refused and invoices with negative lines or totals cannot be created. **No payment path accepts a total of 0 or less**: the credit gateway refuses it in `isAvailableFor()` and again under the invoice lock in `start()` (debiting a negative total would add credit), PayPal and Stripe refuse it, `GatewayRegistry::availableFor()` offers no gateway for it, and `PaymentService::recordPayment()` refuses negative amounts and totals (event `payment.invalid_amount`) and books a payment of 0 only through the `free` path (free orders, renewals and add-on bookings, unchanged) or as a manual payment recorded by staff. A free renewal issued again outside the renewal task (e.g. after an add-on cancellation) is settled as free at once or by the next run of the renewal task.
* Secret order options in the cart are encrypted at rest (`cart-option:<name>` context) and re-encrypted for the order (`order-option:<name>`).
* No inline scripts or styles: the website reads the prices of every cycle from data attributes rendered by the server (`public/assets/js/website.js`); styles are in `public/assets/css/orders.css`.

## Limitations

* At most one bundle per order (the best); components are matched greedily, and a product can appear only once per bundle – use a category for "two of a kind".
* A permanent bundle discount stays on each covered service even when another covered service ends.
* Website "Order" buttons lead to the product page (where options such as the host name are entered and the item is added to the cart); they do not add to the cart directly.
* Add-on booking invoices get no payment reminders (the reminder task covers order, renewal and upgrade invoices); unpaid ones are cancelled after 14 days.
* A partial refund of an add-on booking keeps the add-on; a full refund ends it (next `addons.process` run).

## Tested against fakes only

The add-on provisioner path is tested with `tests/Support/FakeAddonProvisioner.php`; the Proxmox IPv4 provisioner is tested against a Proxmox fake (see SERVER_FEATURES.md). Payments in the tests are recorded with the manual gateway.
