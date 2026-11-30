# Catalog: deleting and archiving products and games

Products and games can be removed from the catalog again – for example after importing the game catalog preset (see [GAMES.md](GAMES.md)) when some games or packages are not wanted. Nothing that running contracts still need is ever deleted: a product that was used is **archived** instead.

## Delete or archive a product

Admin → Products → **Delete** (in the list, or "Delete or archive…" at the bottom of the product form) opens a confirmation page. It works without JavaScript and shows where the product is used:

| Shown | Source | Effect |
|---|---|---|
| Services by status (pending, provisioning, active, suspended, failed, cancelled, terminated); the latest ten with links only with `services.view`, their owners' e-mail addresses only with `customers.view` | `nx_services.product_id` | decides: used |
| Orders by status (also cancelled ones); the latest ten with links only with `orders.view` | `nx_order_items.product_id` | decides: used |
| Package changes from or to the product, open ones counted separately | `nx_service_changes.from_product_id` / `to_product_id` | decides: used |
| Coupons, sales (scope "selected products"), add-ons that list the product | `product_ids` lists | cleaned up on deletion |
| Bundles with the product as a component | `nx_bundles.components` (JSON) | cleaned up on deletion |
| Server templates offered for the product | `nx_server_template_products` | links deleted on deletion |
| Open carts | `nx_cart_items` | items deleted on deletion |
| Price history (§ 11 PAngV) | `nx_product_price_history` | deleted on deletion |
| Game, upgrade group (other products of the group), product line on the website (other products on sale), landing pages that show the product (warning when no other package is left on them) | – | shown only |

### Never used → delete permanently

A product without any service (in any status), order item or package change can be deleted. Everything happens in one transaction that first locks the product row and then checks the usage again:

* the product ID is removed from the product lists of coupons, sales and add-ons;
  * a **coupon** left without products is **deactivated** and stays **restricted to no product** (`product_ids = '0'`, `CouponService::NO_PRODUCTS`) – an empty list would mean "valid for all products". Every coupon check (order, cart, REST API, the permanent coupon that follows a service to a new package, `CouponService::restriction()` / `coversProduct()`) treats it as valid for no product, also if it is activated again; choose new products before activating it;
  * a **sale** of selected products left without products is deactivated;
  * an **add-on** left without products and without categories is deactivated;
* the product is removed from the components of **bundles**, and **every bundle that lost a component is deactivated** – its discount was meant for the whole set and would otherwise apply to fewer products; check the bundle before activating it again;
* cart items, server template links and the price history are deleted, then the product.

The success message names every coupon, sale, add-on and bundle that was deactivated; the audit log entry `product.deleted` lists the changed IDs.

The coupon form has an explicit choice **Products: All products / Only the selected products**. A coupon that has products cannot be saved without a selected product unless "All products" is chosen – so a picker that misses a product, or a coupon whose products were deleted, never turns into a coupon for every product by accident.

### In use → archive

A product with services, orders or package changes is only archived (`nx_products.archived_at`, `is_active = 0`). The row stays, so orders, invoices, services, renewals, package changes and provisioning keep working; admin service and order pages keep showing the product name.

Archived products

* cannot be ordered anywhere: website, store, cart and checkout (also the order transaction), REST API, bundles (an archived product cannot be in an order), package change targets (also for staff), dashboard order buttons, sitemap, website catalog cache – the archive filter holds even if `is_active` is set again by hand;
* are hidden from the product list (tab **Archived** with its count) and from the product pickers of coupons, sales, add-ons, bundles, server templates and the AI text studio – an archived product that a coupon, sale, add-on, bundle or template has already stays selectable there, marked "(archived)", so saving the form never drops it (a template keeps working for the services of the archived product on reinstall). The pickers of coupons, sales, add-ons and bundles list every selected product first and then up to 500 products of the catalog (`ProductRepository::pickerRows()`), so a selected product is never cut off by the limit;
* keep their services: they run, renew at their price and can change to other (non-archived) packages of their upgrade group;
* stay inactive in the product form until they are restored.

**Restore** (archive tab, product form or confirmation page) takes the product back into the catalog as **inactive**; activate it in the form when it should be sold again.

### Race with a new order

The confirmation page shows the state of that moment. If the product is ordered (or otherwise used) before the deletion is confirmed, the transaction sees it and archives the product instead (message "used in the meantime … archived instead of deleted"). Orders lock the product rows, and every new order item and service needs the product row through its foreign key, so an order placed at the same moment either waits for the deletion and then finds no product ("This product is not available."), or is seen by it. Package changes read their target product with a shared lock before they are stored, for the same reason.

The same holds for other writes that started before a deletion: adding a product to the cart reads the product with a shared lock before the item is stored, so a product deleted or archived meanwhile is refused with the normal "This product is not available." (never a foreign key error), and saving the product form locks the product row first – a product deleted meanwhile is not written to and gets no orphan price history ("The product no longer exists.").

## Bulk deletion

The product list filters by **category** and **game** (new), so all packages of a game that is not offered can be removed at once:

1. Filter the list (e.g. Game = Rust), tick the products – the box in the table header selects all shown products (Shift+click ticks a range); without JavaScript the link "Select all shown" does the same – and choose **Delete selected**.
2. The confirmation page (a normal `GET` page, also without JavaScript) lists every selected product with its usage and outcome: *will be deleted* (never used), *will be archived* (in use) or *archived already*, with the totals.
3. **Delete … and archive …** runs `ProductRemoval` for each product in its own transaction – the rules and the race protection of a single deletion apply; a product ordered in the meantime is archived ("used in the meantime"). The result page shows what happened per product and is shown once (reloading it repeats nothing).

At most **200 products** per request (`ProductRemoval::MAX_BULK`); larger selections are refused with a message. Bulk deletion is offered in the catalog tab only, to staff with `products.manage`.

## Delete a game

Admin → Games → game → **Delete or deactivate…** opens a confirmation page (no JavaScript needed) with everything that refers to the game – its services by status (`nx_services.game_id`), order items (`nx_order_items.game_id`), changes of server software from or to one of its variants (`nx_game_software_changes`) – and every product of the game with its usage and outcome (*will be deleted* / *will be archived* / *archived already*).

* **Never ordered** (no service, order item or software change, and every product of the game unused): **Delete the game and its products**. The products are deleted with the rules above (each in its own transaction), then the game in a transaction that locks the game row and checks the references again. Its server software variants go with it (foreign key `CASCADE`), and its cover image and the image variants are removed through `GameImageStore` (unless another game uses the same file; a file that cannot be removed is logged). Audit `game.deleted` plus `product.deleted` per product.
* **In use**: the game can only be **deactivated** (not offered any more; existing servers keep running and renewing, orders and invoices keep its name). In the same step its unused products can be deleted and its used ones archived ("Deactivate the game, delete … and archive … products"), or the game alone is deactivated ("Only deactivate the game"). Archived products keep their game, so a game with an archived product is never deleted. Audit `game.deactivated` (with the remaining references) plus the product entries.
* **Race**: if a product of the game is ordered after the confirmation page was shown, that product is archived and the game is deactivated instead of deleted (warning "still in use … deactivated instead of deleted").

* **Bound to the confirmation**: the form sends the IDs of the products it showed (`product_ids[]`); only those are deleted or archived. A product added to the game after the page was opened is left unchanged and named in the message ("Left unchanged (added after the confirmation)") – the game then stays and is deactivated.
* Every product is audit-logged right after its own deletion or archiving (`GameRemoval::remove()` calls back per product), so a failure later in the request – or the game being deleted by someone else meanwhile ("The game no longer exists.") – never leaves a removed product without its audit entry.

`POST /admin/games/{id}/delete` keeps its address (`config/routes/games.php`) and now takes `mode` (`delete`, the default, or `deactivate`), `products=1` (handle the products first) and `product_ids[]` (the products confirmed). A plain `POST` without `products=1` still refuses to delete a game that has products, as before.

The website catalog cache is dropped after every deletion, archiving, restore and game deletion/deactivation; it also validates itself (`archived_at` is part of its fingerprint).

## Permissions and audit

| Action | Permission | Audit log |
|---|---|---|
| Product list, archive tab | `products.view` | – |
| Confirmation page, delete, archive, restore (single and bulk) | `products.manage` (re-checked in the controller) | `product.deleted`, `product.archived`, `product.restored` |
| Game confirmation page, delete or deactivate a game | `products.manage` (re-checked in the controller) | `game.deleted`, `game.deactivated` (+ the product entries) |

All actions are `POST` with CSRF token.

## Routes

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/products?archived=1&game=&category=` | archive tab, game and category filters of the product list (`select=all` ticks every row shown) |
| GET | `/admin/products/bulk?ids[]=…` | bulk confirmation page (1–200 products) |
| POST | `/admin/products/bulk/delete` | bulk deletion/archiving (`ids[]`, `expected[id]`) → redirect to the result |
| GET | `/admin/products/bulk/result` | result of the last bulk deletion (once) |
| GET | `/admin/products/{id}/delete` | confirmation page |
| POST | `/admin/products/{id}/delete` | delete or archive (`expected` = what the page showed: `delete` or `archive`) |
| POST | `/admin/products/{id}/restore` | restore an archived product (inactive) |
| GET | `/admin/games/{id}/delete` | confirmation page of a game |
| POST | `/admin/games/{id}/delete` | delete or deactivate a game (`mode`, `products`; route in `config/routes/games.php`) |

## REST API

The admin API has no write endpoints for products (only `GET /api/v1/admin/products` with `admin:products:read`), so no `DELETE` endpoint was added. The list now returns `archived_at` (null for products in the catalog) and accepts `?archived=0|1`; without the parameter archived products are listed too, as before.

## Database

Migration `2026_11_30_000150_add_product_archive`: `nx_products.archived_at` (DATETIME NULL, index `idx_nx_products_archived`) and indexes on `nx_service_changes.from_product_id` / `to_product_id` for the usage check. Additive only.

## Code

* `Nebrix\Catalog\ProductUsage` – usage report of a product and contract counts of many products.
* `Nebrix\Catalog\ProductRemoval` – delete-or-archive transaction, restore; drops the website catalog cache afterwards.
* `ProductRepository::NOT_ARCHIVED`, `isArchived()`, `archive()`, `restore()`, `lockInCatalog()`, `pickerCondition()`.
* `Nebrix\Game\GameRemoval` – usage report and delete-or-deactivate of a game (with its products, variants and cover image); `Admin\GameController::confirmDelete()` / `delete()`.
* `Controller\Admin\ProductRemovalController`, trait `Controller\Admin\ReportsProductRemoval` (audit entries and messages), templates `admin/products/delete.twig`, `admin/products/bulk.twig`, `admin/games/delete.twig`, script `public/assets/js/catalog.js`, routes `config/routes/catalog.php`, styles `public/assets/css/catalog.css`, texts `resources/lang/de/catalog.php`.
