# Game catalog

Game servers (Pterodactyl) are offered per game: visitors and customers first choose the game (Minecraft, Rust, Satisfactory, …) and then see that game's packages and configurator. Without games everything works as before – the game server page shows all game server products.

## Games

**Admin → Games** (navigation section *Sales*, below *Products*; `/admin/games`). Viewing needs `products.view`, creating, editing and deleting `products.manage` (re-checked by the controller). Every change is written to the audit log (`game.created`, `game.updated`, `game.deleted`, `game.deactivated`).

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

A game is deleted only after a confirmation page and while no service, order item or software change refers to it; its products can be deleted (never used) or archived (in use) in the same step, otherwise the game is deactivated instead – see [CATALOG.md](CATALOG.md#delete-a-game).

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

Products without a game work as before (product → egg default). With server software variants the variant's egg replaces the game's egg – see *Provisioning with a variant* below.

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

## Server software (variants from Pterodactyl)

A game can offer several Pterodactyl eggs as **server software**, e.g. Vanilla, Paper, Purpur, Forge, Fabric, NeoForge or a proxy (BungeeCord, Velocity) for Minecraft – or Vanilla, TShock and tModLoader for Terraria. Any game with several eggs works, not only Minecraft.

**Admin → Games → game → "Server software (from Pterodactyl)"** (`products.manage`; viewers with `products.view` see the list but cannot load from the panel or save):

1. Choose the Pterodactyl integration. Pterodactyl **1.x**: choose the nest (the panel's nests are listed after the first "Load from Pterodactyl"); **2.x**: optionally a search text (name or description of the egg).
2. **Load from Pterodactyl** reads the eggs through the Application API (`GET /api/application/nests/{nest}/eggs?include=variables` on 1.x, `GET /api/application/eggs?include=variables` on 2.x): name, description, Docker images, startup command and variables. The listing is cached for 5 minutes (`nx_cache`, encrypted); errors of the panel are logged and shown as "Pterodactyl could not be reached or answered with an error".
3. Tick the eggs the game offers and set per variant: display name, short description (both shown to customers), sort order, **minimum memory**, **default**, **Docker image** (egg default or one of the egg's images – nothing else is accepted) and the **mod installer loader** (none, Paper, Purpur, Spigot, Bukkit, Folia, Fabric, Forge, NeoForge, Quilt, Velocity, BungeeCord, Waterfall – the Modrinth loader names).
4. **Save server software**: new eggs are read again from the panel's (cached) listing – never from the form; variants that are no longer ticked are **deactivated, never deleted**. Every row is checked first and the changes are written in one transaction: a refused row (e.g. an image the egg does not have) changes nothing. Exactly one active variant is the default (the first one when none is chosen). Audit: `game.variants_saved`.

**Sync again** refreshes the egg name, description, images and nest of every variant from the panel. Display texts that staff did not change follow the panel, changed ones are kept; an image the egg no longer has falls back to the egg default. Eggs that disappeared are marked **"no longer in Pterodactyl"** (`available = 0`, not offered, never deleted) and become available again when they come back. A panel that cannot be read leaves its variants unchanged. Audit: `game.variants_synced`.

Variants belong to one Pterodactyl integration (egg IDs are per panel): a product only offers the variants of its own integration.

## Choosing the software when ordering

* Game pages, configurators and package cards on the website, the store (`/store?group=gameserver&game=…` and the order page) and the cart show a **"Server software"** select when **more than one** active variant fits the package; the default is preselected and the variant's short description is shown. With one fitting variant there is no select (the order page names it).
* **Minimum memory:** packages below a variant's minimum do not offer it ("Other server software needs a package with more memory"); in the configurator the memory slider starts at the minimum of the chosen software (website: `game-software.js` raises the slider; store: the configurator form reloads with the raised minimum). Package changes keep the minimum of the server's variant: targets are checked with the configuration that would apply (a configurator product with its included memory), smaller ones are neither offered nor accepted (customers and staff), the configurator refuses less memory, and a queued change is checked again when it is applied – below the minimum it ends as failed (log, audit `service.change_failed`) without touching the server. Package changes are refused while a software change is queued or running, and a queued one waits until it has finished.
* The choice is the order option **`server_software`** (variant ID) – also in the REST API (`options.server_software`). `Nebrix\Game\VariantChoice` checks it on the server when the line is prepared and again inside the order transaction: unknown, inactive or unavailable variants, variants of another game or panel, variants that need more memory than the package/configuration and any choice for a product that offers none are refused ("Choose one of the offered server software variants." / "This server software needs more memory than this package has."); without a choice the default variant (or the first one that fits) is used. A variant deactivated after it was put into the cart makes the cart line fail with a message; the checkout is refused.
* Order items and services keep the variant and its **name as ordered** (`game_variant_id`, `game_variant_name`), like the game. The order and invoice line description names it ("Server software: Paper"), the cart, the customer service page ("Game server · Minecraft · Paper"), the admin service list and page and the admin order page show it.
* A product that sets **its own egg** keeps that egg and offers no choice (product-level egg wins).

### Provisioning with a variant

`GameServerSettings::resolve($config, $game, $variant)`:

| Setting | Product without its own egg, with a variant |
|---|---|
| Egg (and nest on 1.x) | the variant's |
| Docker image | product → variant (its chosen image) → game (only when the variant uses the game's egg) → egg default |
| Environment | egg defaults ← game values (only when the variant uses the game's egg) ← product values |

A product with its own egg ignores the variant (table above, column "own egg"); services without a variant (ordered before) keep the previous rules. The mod installer uses the **loader of the server's variant** (a variant without loader: no installer for that server), servers without a variant the loader of the game; proxies (Velocity, BungeeCord, Waterfall) install into `plugins/`.

## Changing the software later

**"Change software"** on the game server page (button in the "Play now" section) – for the owner and team members with `services.manage` when the owner's customer group may manage services (others get 404) – and on the admin service page (`services.manage`):

1. Choose another active variant of the same game and panel that fits the server's memory (the current one, inactive, unavailable and too large variants are not offered).
2. The page warns that **the server is reinstalled and files may be lost** (worlds, configurations, plugins, mods) and offers **"Create a backup now"** (the existing backup action) when the server has backups; the change needs a confirmation checkbox and a confirm dialog.
3. A queued job (`game.software_change`, 3 attempts) sends `PATCH /api/application/servers/{id}/startup` with the variant's egg, the egg's startup command, the image (rules above) and the environment = egg defaults ← **values the customer set that the new egg shares** ← game values (with the game's egg) ← product values, limited to the egg's variables, `skip_scripts: false`. Kept are the current values (Application API `container.environment`) of variables that the new egg has under the same name and marks as user-editable (e.g. server name, RCON/server passwords, player limit) – except software-specific ones whose name contains VERSION, BUILD, JAR/JARFILE, DOWNLOAD/DL, INSTALLER, LOADER, MODPACK, BRANCH or STARTUP (e.g. `MC_VERSION`, `BUILD_NUMBER`, `SERVER_JARFILE`), which get the new egg's defaults like all other variables; the change page says so, and the audit entry lists the names of the kept variables (never values) – then `POST /api/application/servers/{id}/reinstall`. The two steps are recorded (`queued` → `applying` → `egg_applied` → `reinstalling` → `done`/`failed`): as soon as the new egg is applied the service records the new variant (`game_variant_id`/`_name`, the mod installer follows it), and a retry after a failed reinstall only repeats the reinstall. Status changes only move forward from the expected previous status, so a change the scheduler gave up is never revived by a late job.
4. Progress: the live status shows "The server software is being changed · The server is being reinstalled" (task `software_change` in `nx_service_tasks`); the scheduler task `live.tasks` asks the Application API (`GET /api/application/servers/{id}`, no client key needed) until the reinstall has ended: no status → `done`; `install_failed` or `reinstall_failed` → `failed`; `installing`, `restoring_backup` and any other status (e.g. `suspended`, values of newer panels) → still waiting, until the 6-hour expiry gives it up. The same mapping (`PterodactylClient::taskOutcome()`) follows backup restores.

Refused while another task of the server runs (setup, backup, restore, snapshot, an earlier software change), while a package change is open – also one waiting for its payment or scheduled for the end of the term – and while the server is not active. When the job runs it checks the variant again (active, egg available, same game and panel, minimum memory of the server) and fails without contacting the panel otherwise. A change reinstalls the server, so customers share the budget of the reinstall action: 3 per hour and server (limiter key `service-reinstall:<id>`), and only changes that are really queued count – refused requests cannot lock the owner out. While a change is queued or running, backups (create, restore, delete), the reinstall action, the mod installer (install, remove) and package changes are refused (customers, staff, REST API and bulk actions – power signals and backup downloads stay allowed); audit `service.software_change_requested` (with `staff`) and `service.software_changed`. A failed job marks the change and its task failed (log, audit `service.software_change_failed`); customers see "The change did not succeed. Our team has been notified.", staff see the error on the admin page (`nx_game_software_changes.error`). When the new egg was already applied but the reinstall failed, the service keeps the new variant (it is what the server has, the old startup is not restored) and the page offers the same software again ("current – reinstall to repair") to reinstall the server. Files installed through the mod installer stay listed after a change (they may no longer exist on the server).

## Game catalog preset ("Spielkatalog-Vorlage")

**Admin → Games → "Import preset"** (`products.manage`) or

```
bin/nebrix games:import-preset --integration=ID [--location=ID] [--dry-run]
```

imports `resources/games/preset.php` (a PHP data file: games, texts, eggs/aliases, query and mod settings, products and prices – edit it before importing to change the offer). Always preview first (`--dry-run` on the CLI); the import is audit-logged (`game.preset_imported` with what was planned and what was created). Each game is created in its own transaction: a run that stops (e.g. a database error) keeps the games created until then, writes the audit entry with `complete: false` and shows a generic message (details only in the log) – run the import again to add the rest.

* **Games** (German short description and description with a few feature bullets): Minecraft (Java), Rust, Satisfactory, Team Fortress 2, ARK: Survival Evolved, Garry's Mod, Counter-Strike 2, Valheim, Palworld, Project Zomboid, 7 Days to Die, Terraria, Factorio, Enshrouded, Unturned, Don't Starve Together.
* **Egg matching:** the eggs of the integration are loaded (1.x: of every nest) and compared by **normalised name**: lowercase, apostrophes removed, other characters become spaces, the words "server", "dedicated" and "egg" are ignored – so "Garry's Mod", "Garrys Mod" and alias "gmod", "ARK: Survival Evolved"/"Ark SE", "Counter-Strike 2"/"CS2", "Team Fortress 2"/"TF2", "Valheim Dedicated Server" all match. Each egg entry of a game takes the first panel egg that equals one of its aliases (in alias order). Minecraft: Paper (default, loader paper), Vanilla ("Vanilla Minecraft"), Purpur, Spigot, Fabric (min. 4 GB), Forge ("Forge Minecraft", min. 6 GB), NeoForge (min. 6 GB), Sponge ("Sponge (SpongeVanilla)"), BungeeCord, Velocity – with their Modrinth loaders (Vanilla and Sponge: none; a "Waterfall" egg counts as BungeeCord). Terraria: Vanilla, TShock, tModLoader (min. 4 GB).
* **Matched games** are created **active** with their eggs as server software variants (game egg = default variant). **Unmatched games** are created **inactive** with **inactive products** and the hint **"Assign an egg"**: load the server software on the game page, then activate the game and its products.
* **Nothing existing is overwritten:** games and products are matched by their address (slug); an existing game is skipped together with its products, an existing product slug is skipped. A second run changes nothing.
* **Status query:** Minecraft → Server List Ping; Steam/A2S only where well established: Team Fortress 2, Garry's Mod, Counter-Strike 2, Rust, ARK, 7 Days to Die (offset 0), Valheim and Unturned (query port = game port + 1); the others have none. Adjust the offset on the game page if your eggs use another query port (e.g. ARK's separate query port).
* **Covers:** generated placeholder artwork (gradient, game initials, a simple gamepad icon – no logos or publisher artwork) in `resources/games/covers/<slug>.png`, stored through the game image store (random name, variants). **Replace them with licensed artwork** (game page → cover image).
* **Products** per game: category game server, the game, the Pterodactyl integration and the location of the import form (`--location`; empty = the panel's only location), automatic setup, unlimited stock, upgrade group = game address (package changes within the game), product line **"Pakete"** – plus a **configurator** ("Konfigurator") for Minecraft, Rust, Satisfactory, ARK, Garry's Mod, Palworld and Enshrouded. CPU = cores × 100 %, disk, 2–5 backups, 0–3 databases, 0–2 additional ports. Billing: monthly, plus quarterly (−5 %) and annually (−10 %).

### Prices

The panel stores **net** prices; the preset holds the **gross** monthly prices incl. 19 % VAT and the importer stores `net = gross / 1.19` rounded to the cent. The website shows `net + VAT` (VAT rounded half up, `Money::tax()`), which reaches most `,99` prices exactly. **7,99 €, 8,99 €, 9,99 € and 11,99 € cannot be shown with 19 % VAT and whole-cent net prices** (e.g. 7,55 € net → 8,98 €, 7,56 € net → 9,00 €); those products get the **next lower price (x,98 €)** and are marked "instead of …" in the preview and the CLI (¹ below). To get `,99` there, choose other gross prices in `preset.php` before the import or change the products afterwards.

| Game | Product | Memory / CPU / disk | Backups / DBs / ports | Net | Gross shown | Target gross |
|---|---|---|---|---:|---:|---:|
| Minecraft (Java) | Minecraft 4 GB | 4 GB / 2 cores / 20 GB | 2 / 1 / 0 | 4,19 € | 4,99 € | 4,99 € |
| Minecraft (Java) | Minecraft 8 GB | 8 GB / 3 cores / 40 GB | 3 / 2 / 1 | 7,55 € | 8,98 € ¹ | 8,99 € |
| Minecraft (Java) | Minecraft 12 GB | 12 GB / 4 cores / 60 GB | 4 / 2 / 1 | 10,92 € | 12,99 € | 12,99 € |
| Minecraft (Java) | Minecraft 16 GB | 16 GB / 4 cores / 80 GB | 5 / 3 / 2 | 14,28 € | 16,99 € | 16,99 € |
| Minecraft (Java) | Minecraft Konfigurator (from) | 4–24 GB / 2–6 cores / 20–120 GB | 2–10 / 1–5 / 0–3 | 5,03 € | 5,99 € | 5,99 € |
| Rust | Rust 8 GB | 8 GB / 3 cores / 40 GB | 2 / 1 / 1 | 10,92 € | 12,99 € | 12,99 € |
| Rust | Rust 12 GB | 12 GB / 4 cores / 60 GB | 3 / 1 / 1 | 15,12 € | 17,99 € | 17,99 € |
| Rust | Rust 16 GB | 16 GB / 6 cores / 80 GB | 4 / 2 / 2 | 19,32 € | 22,99 € | 22,99 € |
| Rust | Rust Konfigurator (from) | 8–24 GB / 3–8 cores / 40–120 GB | 2–10 / 1–3 / 1–3 | 11,76 € | 13,99 € | 13,99 € |
| Satisfactory | Satisfactory 8 GB | 8 GB / 3 cores / 30 GB | 2 / 0 / 1 | 10,92 € | 12,99 € | 12,99 € |
| Satisfactory | Satisfactory 12 GB | 12 GB / 4 cores / 40 GB | 3 / 0 / 1 | 15,12 € | 17,99 € | 17,99 € |
| Satisfactory | Satisfactory 16 GB | 16 GB / 6 cores / 50 GB | 4 / 0 / 1 | 19,32 € | 22,99 € | 22,99 € |
| Satisfactory | Satisfactory Konfigurator (from) | 8–24 GB / 3–8 cores / 30–80 GB | 2–10 / 0–0 / 1–3 | 11,76 € | 13,99 € | 13,99 € |
| Team Fortress 2 | Team Fortress 2 2 GB | 2 GB / 1 core / 15 GB | 2 / 1 / 0 | 4,19 € | 4,99 € | 4,99 € |
| Team Fortress 2 | Team Fortress 2 4 GB | 4 GB / 2 cores / 25 GB | 3 / 1 / 1 | 6,71 € | 7,98 € ¹ | 7,99 € |
| ARK: Survival Evolved | ARK 8 GB | 8 GB / 3 cores / 60 GB | 2 / 0 / 1 | 11,76 € | 13,99 € | 13,99 € |
| ARK: Survival Evolved | ARK 12 GB | 12 GB / 4 cores / 80 GB | 3 / 0 / 2 | 15,96 € | 18,99 € | 18,99 € |
| ARK: Survival Evolved | ARK 16 GB | 16 GB / 6 cores / 100 GB | 4 / 0 / 2 | 21,00 € | 24,99 € | 24,99 € |
| ARK: Survival Evolved | ARK Konfigurator (from) | 8–24 GB / 3–8 cores / 60–150 GB | 2–10 / 0–0 / 1–3 | 12,60 € | 14,99 € | 14,99 € |
| Garry's Mod | Garry's Mod 4 GB | 4 GB / 2 cores / 20 GB | 2 / 1 / 0 | 5,87 € | 6,99 € | 6,99 € |
| Garry's Mod | Garry's Mod 6 GB | 6 GB / 3 cores / 30 GB | 3 / 2 / 1 | 8,39 € | 9,98 € ¹ | 9,99 € |
| Garry's Mod | Garry's Mod 8 GB | 8 GB / 4 cores / 50 GB | 4 / 3 / 1 | 10,92 € | 12,99 € | 12,99 € |
| Garry's Mod | Garry's Mod Konfigurator (from) | 4–12 GB / 2–6 cores / 20–80 GB | 2–10 / 1–5 / 0–3 | 6,71 € | 7,98 € ¹ | 7,99 € |
| Counter-Strike 2 | Counter-Strike 2 4 GB | 4 GB / 2 cores / 60 GB | 2 / 1 / 0 | 6,71 € | 7,98 € ¹ | 7,99 € |
| Counter-Strike 2 | Counter-Strike 2 8 GB | 8 GB / 3 cores / 80 GB | 3 / 1 / 1 | 10,07 € | 11,98 € ¹ | 11,99 € |
| Valheim | Valheim 4 GB | 4 GB / 2 cores / 15 GB | 2 / 0 / 1 | 6,71 € | 7,98 € ¹ | 7,99 € |
| Valheim | Valheim 8 GB | 8 GB / 3 cores / 25 GB | 3 / 0 / 1 | 10,07 € | 11,98 € ¹ | 11,99 € |
| Palworld | Palworld 8 GB | 8 GB / 3 cores / 30 GB | 2 / 0 / 1 | 10,92 € | 12,99 € | 12,99 € |
| Palworld | Palworld 16 GB | 16 GB / 4 cores / 50 GB | 4 / 0 / 1 | 18,48 € | 21,99 € | 21,99 € |
| Palworld | Palworld Konfigurator (from) | 8–24 GB / 3–6 cores / 30–80 GB | 2–10 / 0–0 / 1–3 | 11,76 € | 13,99 € | 13,99 € |
| Project Zomboid | Project Zomboid 4 GB | 4 GB / 2 cores / 20 GB | 2 / 0 / 1 | 6,71 € | 7,98 € ¹ | 7,99 € |
| Project Zomboid | Project Zomboid 8 GB | 8 GB / 3 cores / 30 GB | 3 / 1 / 1 | 10,07 € | 11,98 € ¹ | 11,99 € |
| 7 Days to Die | 7 Days to Die 8 GB | 8 GB / 3 cores / 30 GB | 2 / 0 / 1 | 10,92 € | 12,99 € | 12,99 € |
| 7 Days to Die | 7 Days to Die 12 GB | 12 GB / 4 cores / 40 GB | 3 / 0 / 2 | 15,12 € | 17,99 € | 17,99 € |
| Terraria | Terraria 2 GB | 2 GB / 1 core / 10 GB | 2 / 0 / 0 | 3,35 € | 3,99 € | 3,99 € |
| Terraria | Terraria 4 GB | 4 GB / 2 cores / 15 GB | 3 / 0 / 1 | 5,03 € | 5,99 € | 5,99 € |
| Factorio | Factorio 2 GB | 2 GB / 1 core / 10 GB | 2 / 0 / 0 | 4,19 € | 4,99 € | 4,99 € |
| Factorio | Factorio 4 GB | 4 GB / 2 cores / 15 GB | 3 / 0 / 1 | 6,71 € | 7,98 € ¹ | 7,99 € |
| Enshrouded | Enshrouded 8 GB | 8 GB / 3 cores / 30 GB | 2 / 0 / 1 | 10,92 € | 12,99 € | 12,99 € |
| Enshrouded | Enshrouded 16 GB | 16 GB / 4 cores / 50 GB | 4 / 0 / 1 | 18,48 € | 21,99 € | 21,99 € |
| Enshrouded | Enshrouded Konfigurator (from) | 8–24 GB / 3–6 cores / 30–80 GB | 2–10 / 0–0 / 1–3 | 11,76 € | 13,99 € | 13,99 € |
| Unturned | Unturned 2 GB | 2 GB / 1 core / 10 GB | 2 / 0 / 1 | 3,35 € | 3,99 € | 3,99 € |
| Unturned | Unturned 4 GB | 4 GB / 2 cores / 15 GB | 3 / 1 / 1 | 5,03 € | 5,99 € | 5,99 € |
| Don't Starve Together | Don't Starve Together 2 GB | 2 GB / 1 core / 10 GB | 2 / 0 / 1 | 3,35 € | 3,99 € | 3,99 € |
| Don't Starve Together | Don't Starve Together 4 GB | 4 GB / 2 cores / 15 GB | 3 / 0 / 1 | 5,03 € | 5,99 € | 5,99 € |

¹ The target price cannot be shown with 19 % VAT and whole-cent net prices; the next lower price is used.

Configurator: the included resources and the base price are those of the smallest package plus 1,00 € (gross); each additional unit costs (gross / net): memory per GB Minecraft 1,10 / 0,92 €, Rust and Satisfactory 1,40 / 1,18 €, ARK 1,55 / 1,30 €, Garry's Mod 1,65 / 1,39 €, Palworld and Enshrouded 1,25 / 1,05 €; CPU core 1,00 / 0,84 €; 10 GB disk 0,30 / 0,25 €; backup 0,30 / 0,25 €; database 0,20 / 0,17 €; additional port 0,40 / 0,34 €. Every package is cheaper than the same configuration in the configurator (tested).

**Adjusting prices:** before the import edit the gross prices (cents) in `resources/games/preset.php` (`packages`: memory GB, gross price, cores, disk GB, backups, databases, ports; `configurator`: maximum values and the gross memory price per GB; global unit prices under `configurator`). After the import change the products as usual (Admin → Products: net price, billing cycles, promotions); the preset is not read again.

## Singular and plural

`Translator::plural($message, $count, $replace)` / `pluralTo($locale, …)` choose between the forms of a text written as `singular|plural` – in the key and in the translation (`':n database|:n databases' => ':n Datenbank|:n Datenbanken'`). `:n` and `:count` are replaced by the number; a text without `|` is used as is. Templates use the filter `text|plural(count, params)` (a `null` count translates normally). English and German use "exactly one = singular"; `Translator::pluralIndex()` is the place for languages with other rules. Resource texts of package cards, configurators (also the live preview in `website.js`), order items and upgrade invoices use it; `tests/Unit/View/PluralTest.php` checks that every text with forms has a German translation with the same number of forms.

## Configurator display

* Range sliders on the website and in the customer area are drawn by the stylesheets (track, filled part, thumb, focus ring) for WebKit/Blink and Firefox, in the dark website and the light and dark customer area. The filled part follows a custom property set by `website.js` / `app.js` through the CSSOM (allowed by the CSP; Firefox also uses `::-moz-range-progress`).
* With one billing cycle the configurator shows "Monthly – 2,99 €" as text that follows the configured price; with several cycles every option of the select shows its cycle and the price of the current configuration.

## Database

Migration `2026_11_30_000080_create_games`: table `nx_games`; columns `nx_products.game_id`, `nx_order_items.game_id`/`game_name`, `nx_services.game_id`/`game_name` (foreign keys `ON DELETE SET NULL`). Additive only.

Server software (all additive):

| Migration | Change |
|---|---|
| `2026_11_30_000140_create_game_variants` | table `nx_game_variants` (game, integration, nest, egg, display name, description, Docker image, mod loader, minimum memory, sort, default, active, available, egg name/description/images of the last sync, synced_at); unique per game, integration and egg |
| `2026_11_30_000141_add_game_variant_to_orders_and_services` | `nx_order_items.game_variant_id`/`game_variant_name`, `nx_services.game_variant_id`/`game_variant_name` (foreign keys `ON DELETE SET NULL`) |
| `2026_11_30_000142_create_game_software_changes` | table `nx_game_software_changes` (service, from/to variant and names, status queued → applying → reinstalling → done/failed, requested by, by staff, error) |

The catalog cache fingerprint covers `nx_game_variants` (and the products' integration), so a changed, deactivated or synchronised variant is visible on the next page view.

## Tested against

Feature and integration tests against MariaDB. Pterodactyl is **tested against a mock only** (`FakeHttp`, Pterodactyl 1.x with nests and 2.x without); real panels were not contacted. The server software (egg listings, sync, provisioning payload, startup change and reinstall, reinstall status) and the preset import are **tested against a mock only** as well (`tests/Support/FakePterodactyl.php`, 1.x and 2.x, including errors): `GameVariantTest`, `GameVariantOrderTest`, `GameSoftwareChangeTest`, `GamePresetTest`. Before going live, load the eggs of your panel once, check the matches in the preset preview (`--dry-run`) and change the software of a test server. The slider styling was checked with headless Chromium only (Firefox rules are written but not rendered in a test).

## Limitations

* Landing pages can show the packages of the game server page (with tabs per game) but cannot be limited to one game yet; use a product line for that.
* The REST API lists game server products without their game (products of inactive games are not listed).
* A product moved to another game keeps existing services on their ordered game; their package changes are offered within that game only.
* Images are stored as uploaded apart from the removed metadata (no resizing).
* Changing the server software reinstalls the server with the new egg; whether files survive depends on the egg's install script – customers are told to make a backup first. Mods installed through the panel stay listed after a change.
* Variants are per panel: a game sold on two Pterodactyl integrations needs its eggs loaded from both.
* The REST API accepts `options.server_software` but does not list the variants of a product.
* 7,99 / 8,99 / 9,99 / 11,99 € cannot be shown exactly with 19 % VAT (whole-cent net prices); the preset uses x,98 € there.
* The preset covers are placeholders, not game artwork.
