# Game catalog

Game servers (Pterodactyl) are offered per game: visitors and customers first choose the game (Minecraft, Rust, Satisfactory, …) and then see that game's packages and configurator. Without games everything works as before – the game server page shows all game server products.

## Games

**Admin → Games** (navigation section *Sales*, below *Products*; `/admin/games`). Viewing needs `products.view`, creating, editing and deleting `products.manage` (re-checked by the controller). Every change is written to the audit log (`game.created`, `game.updated`, `game.deleted`).

| Field | Meaning |
|---|---|
| Name, address | Address = `/products/gameserver/<address>` (lowercase letters, numbers, single dashes; unique). |
| Short description | Card of the game picker, below the name on the game page, meta description. |
| Description (Markdown) | Shown on the game page. The safe Markdown renderer of the marketing area: everything is escaped, links only `http(s)`, `mailto`, site paths. |
| Cover image | PNG/JPEG, max. 2 MB and 4096×4096 px, ideally 16:9. Same handling as marketing images (type by content, metadata removed, random name), stored under `storage/uploads/games` – include it in backups. Use only images you may publish (no publisher logos without permission). |
| Sort order, active | Order of the cards. Inactive games and their products disappear from the website, the store, the cart and the REST API, and the products can no longer be ordered (see *Inactive games*). |
| Nest ID (1.x), egg ID, Docker image, environment | Pterodactyl mapping, used for every product of the game that does not set its own value (see below); the Docker image and environment only for products that use the game's egg. Environment = JSON object of egg variables. |
| Minimum memory / disk / CPU cores | Products of the game must include at least this much (the product form refuses less; a raised minimum lists the products below it on the game form). The game page shows them as "from …". |
| Notes for the start | Plain text shown to customers on their game server (e.g. "The first start downloads the game files"). |

A game that products or services refer to cannot be deleted – deactivate it.

## Products

The product category keeps its key `minecraft` (existing products, services, sales and add-ons continue to work) but is called **Game server** everywhere. The product form has a **Game** select. One product belongs to at most one game; a configurator product per game is possible (create one product with *Configurator* per game).

* Without a game the product needs its own egg ID (as before).
* With a game the egg ID may stay empty; an egg entered on the product overrides the game's egg (together with the product's nest ID) – and then the game's Docker image and environment are not used either (they belong to the game's egg).
* The product's resources must meet the game's minimum.

## Provisioning

`Nebrix\Game\GameServerSettings::resolve()` decides what `PterodactylProvisioner` sends when the server is created. The game's Docker image and environment are made for the game's egg, so they are used only when the server gets the game's egg:

| Setting | Product without its own egg (or with the game's egg ID) | Product with its own, different egg |
|---|---|---|
| Egg (and nest for Pterodactyl 1.x) | the game's egg and nest (a product naming the game's egg ID keeps its own nest if it sets one) | the product's egg and nest |
| Docker image | product → game → egg default | product → egg default (never the game's image) |
| Environment | egg defaults, overridden by the game's values, overridden by the product's values | egg defaults, overridden by the product's values (never the game's values) |

Products without a game work as before (product → egg default).

The game is read when the server is set up, so a corrected game mapping also helps services whose setup failed. Without any egg the provisioning stops with an error before anything is created. Package changes only change limits (as before) and only offer products of the same game.

## Website

* `/products/gameserver` – with active games that have public products: the **game picker** (cover, name, short description, "from X per month" = lowest current price incl. promotions and VAT, compared per month, sold-out state when every product of the game is sold out). Products without a game follow under *More game servers* in their tabs. Without games the page is unchanged.
* `/products/gameserver/{game}` – header (name, short description, image, minimum resources), the promotion banner of the game's products, the configurator and package tabs exactly as on the product pages, the description and the advantages of the game server page. Canonical address, `BreadcrumbList` and `Product`/`Offer` JSON-LD, preview image = cover. 404 for unknown or inactive games and games without public products.
* Tabs are named after the product line, or the game (game page) – the kind (*Configurator*, *Packages*) alone when there is neither; the page title is no longer repeated on every tab. Landing pages that show the game server page get tabs per game.
* `/sitemap.xml` lists every game page; `robots.txt` already allows `/products` and `/media/`.
* Cover images: `/media/games/{name}` – public only while the game is active (staff with `products.view` also see inactive ones), served as attachment with `nosniff` and `Content-Security-Policy: default-src 'none'; sandbox`.

## Store and orders

* The customer menu has the group **Game servers**. `/store?group=gameserver` shows game cards (with the lowest price for the customer and the number of offers), `/store?group=gameserver&game={game}` the packages and configurators of that game. A search shows packages directly (with their game). The order page names the game and links back to it.
* Order items (`nx_order_items.game_id`, `game_name`) and services (`nx_services.game_id`, `game_name`) keep the game and its name **as ordered** – renaming the game later does not change orders, invoices or services. The customer's service list and page, the admin service list and page show "Game server · Minecraft"; the admin order page shows the game per item.

## Inactive games

Deactivating a game stops its sales; it does not touch existing servers:

* Its products are no longer orderable anywhere: the store (listing, game page and `/store/{product}` – 404), the cart (adding is refused; items added before show "This product is not available." and the checkout is refused), the REST API (`GET /api/v1/products` does not list them, `GET /api/v1/products/{id}` and `POST /api/v1/orders` answer 404) and the order transaction itself (checked again with the product rows locked). The rule is part of orderability: `ProductRepository::GAME_ACTIVE` (SQL, used by `orderable()`, `publicListing()` and the package-change candidates) and `ProductRepository::isOrderable()` / `gameActive()` (one product: order service, store, API).
* Package changes: products of an inactive game are not offered as targets – neither to the customer nor to staff – and services of the game cannot change their configured resources.
* **Existing services keep running and renewing**: renewal invoices, payment, suspension and termination work as before, orders placed before are still set up with the game's mapping, and the service page keeps the game's notes. Activating the game again makes its products orderable again.

## Singular and plural

`Translator::plural($message, $count, $replace)` / `pluralTo($locale, …)` choose between the forms of a text written as `singular|plural` – in the key and in the translation (`':n database|:n databases' => ':n Datenbank|:n Datenbanken'`). `:n` and `:count` are replaced by the number; a text without `|` is used as is. Templates use the filter `text|plural(count, params)` (a `null` count translates normally). English and German use "exactly one = singular"; `Translator::pluralIndex()` is the place for languages with other rules. Resource texts of package cards, configurators (also the live preview in `website.js`), order items and upgrade invoices use it; `tests/Unit/View/PluralTest.php` checks that every text with forms has a German translation with the same number of forms.

## Configurator display

* Range sliders on the website and in the customer area are drawn by the stylesheets (track, filled part, thumb, focus ring) for WebKit/Blink and Firefox, in the dark website and the light and dark customer area. The filled part follows a custom property set by `website.js` / `app.js` through the CSSOM (allowed by the CSP; Firefox also uses `::-moz-range-progress`).
* With one billing cycle the configurator shows "Monthly – 2,99 €" as text that follows the configured price; with several cycles every option of the select shows its cycle and the price of the current configuration.

## Database

Migration `2026_11_30_000080_create_games`: table `nx_games`; columns `nx_products.game_id`, `nx_order_items.game_id`/`game_name`, `nx_services.game_id`/`game_name` (foreign keys `ON DELETE SET NULL`). Additive only.

## Tested against

Feature and integration tests against MariaDB. Pterodactyl is **tested against a mock only** (`FakeHttp`, Pterodactyl 1.x with nests and 2.x without); real panels were not contacted. The slider styling was checked with headless Chromium only (Firefox rules are written but not rendered in a test).

## Limitations

* Landing pages can show the packages of the game server page (with tabs per game) but cannot be limited to one game yet; use a product line for that.
* The REST API lists game server products without their game (products of inactive games are not listed).
* A product moved to another game keeps existing services on their ordered game; their package changes are offered within that game only.
* Images are stored as uploaded apart from the removed metadata (no resizing).
