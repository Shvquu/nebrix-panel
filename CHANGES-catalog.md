# Changes: catalog (deleting and archiving products and games)

To be merged into CHANGELOG / ADMIN_GUIDE / DATABASE by the lead; details in [DOCUMENTATION/CATALOG.md](DOCUMENTATION/CATALOG.md).

## User-visible changes

* **Admin → Products → Delete**: confirmation page (no JavaScript needed) that shows where the product is used (services by status, orders, package changes, coupons, sales, add-ons, bundles, server templates, carts, price history, game, upgrade group, product line, landing pages).
  * Never used → **delete permanently** in one locked transaction; the product is removed from coupons, sales, add-ons and bundles (a coupon, sale or add-on left without products and a bundle with fewer than two components is deactivated and named in the message), cart items, template links and price history are deleted.
  * In use → **archive**: the product stays for its services, orders, invoices, renewals and package changes, becomes inactive and is no longer orderable anywhere (website, store, cart/checkout, REST API, bundles, package change targets, sitemap, catalog cache) – also if `is_active` is set again by hand. Services keep renewing and can change to other packages.
  * An order placed between the confirmation page and the confirmation turns the deletion into archiving.
* Product list: tabs **Catalog** / **Archived** with counts, "Delete" per row, "Restore" for archived products; the state filter value "Archived" (= inactive) is now called "Inactive".
* Product form: note and "Restore" for archived products (they stay inactive until restored), section "Delete product" for the others.
* **Bulk deletion**: product list filter by game (and category), checkboxes with "select all shown" (header box with JavaScript, link without), "Delete selected" → confirmation page with the outcome per product (delete / archive / archived already) → result page per product (max. 200 products per request).
* Pickers of coupons, sales, add-ons, bundles, server templates and the AI text studio hide archived products unless already selected (marked "(archived)").
* REST API: `GET /api/v1/admin/products` returns `archived_at` and accepts `?archived=0|1` (no product write endpoints exist, so no `DELETE` endpoint).

## Migrations

* `2026_11_30_000150_add_product_archive`: `nx_products.archived_at` DATETIME NULL + index `idx_nx_products_archived`; indexes `idx_nx_service_changes_from_product`, `idx_nx_service_changes_to_product`.

## Settings

None.

## Permissions

No new permission. Deleting, archiving and restoring need `products.manage` (description changed to "Create, edit, archive and delete products"); the list and archive tab need `products.view`.

## Routes (config/routes/catalog.php)

* `GET /admin/products/{id}/delete`, `POST /admin/products/{id}/delete`, `POST /admin/products/{id}/restore`
* `GET /admin/products/bulk`, `POST /admin/products/bulk/delete`, `GET /admin/products/bulk/result`

## Audit log

`product.deleted` (name, slug, category, changed coupon/sale/add-on/bundle IDs, deactivated IDs, counts of template links, cart items, price history rows), `product.archived` (name, counts of services, order items, package changes), `product.restored`.

## Scheduler tasks, mail templates

None.

## Shared files touched

`src/Repository/ProductRepository.php` (archive filter in `orderable()`, `isOrderable()`, `publicListing()`, filters of `all()`, new helpers), `src/Service/ServiceChangeService.php` (archived products are no change target, target read with a shared lock), `src/Website/CatalogCache.php` (fingerprint column), `src/Controller/Marketing/SeoController.php` (sitemap), product pickers in `Admin\CouponController`, `SaleController`, `AddonController`, `BundleController`, `ServerTemplateController`, `AiTextController`, `Admin\ProductController` (tabs, archived stay inactive), `Api\Admin\CatalogController`, `Api\Resource`, `Api\OpenApi`, `DOCUMENTATION/API.md`, `src/Authorization/Permission.php` (description), `resources/views/admin/products/index.twig` + `form.twig`. New assets: `public/assets/css/catalog.css`, `public/assets/js/catalog.js` (included only by the catalog pages).

## Tested only against fakes

Nothing external is involved.

## Limitations

* An archived product keeps its slug, so a new product cannot use the same address.
* A cart item added at the very moment of a deletion fails with a database error for that one request (the foreign key refuses it); the product is gone either way.
* Concurrent orders are serialised by the product row lock; this was reasoned about and covered sequentially in the tests (order between confirmation and execution), not with two parallel connections.
