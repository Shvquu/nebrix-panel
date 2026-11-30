# Changes: games2 (server software variants, software change, game catalog preset)

Details: `DOCUMENTATION/GAMES.md` (sections *Server software*, *Choosing the software when ordering*, *Changing the software later*, *Game catalog preset*, *Prices*, *Database*, *Limitations*).

## User-visible changes

- **Admin → Games → game → "Server software (from Pterodactyl)"**: load the eggs of a Pterodactyl integration (1.x: per nest; 2.x: search), tick the eggs a game offers, set display name, short description, sort, minimum memory, default, Docker image (egg default or one of the egg's images) and the Modrinth loader of the mod installer; "Sync again" refreshes egg data, eggs that disappeared are marked unavailable (never deleted).
- **Ordering**: website game pages, package cards, configurators, the store listing/order page and the cart show a "Server software" select when more than one variant fits the package (default preselected). The choice (`server_software`) is validated on the server; order items, invoices, services and admin pages show it. Packages below a variant's minimum memory do not offer it; the configurator starts at the variant's minimum. Provisioning uses the variant's egg, nest, image and the egg defaults (product-level egg still wins).
- **"Change software"** on the customer game server page and the admin service page: choose another variant → warning (reinstall, files may be lost, backup action) → queued job PATCHes the server startup and reinstalls; progress in the live status; mod installer follows the new variant.
- **Admin → Games → "Import preset"** and `bin/nebrix games:import-preset --integration=ID [--location=ID] [--dry-run]`: 16 games with German texts, placeholder covers, query/mod settings, eggs matched by name/aliases (Minecraft variants with Modrinth loaders), packages and configurators with prices. Unmatched games are created inactive ("Assign an egg"); nothing existing is overwritten.
- Mod installer: new loaders Velocity, BungeeCord, Waterfall (proxy plugins); a server's variant decides the loader.
- Fix: palette PNG uploads no longer break the WebP/AVIF image variants (`src/Marketing/ImageVariants.php`).

## Prices of the preset (gross incl. 19 % VAT → net)

Targets as requested; **7,99 / 8,99 / 9,99 / 11,99 € cannot be shown with 19 % VAT and whole-cent net prices** (e.g. net 7,55 € → 8,98 €, 7,56 € → 9,00 €). The importer uses the next lower price (x,98 €) and marks it in the preview/CLI. Affected: Minecraft 8 GB (8,98), TF2 4 GB (7,98), Garry's Mod 6 GB (9,98), CS2 4/8 GB (7,98/11,98), Valheim 4/8 GB (7,98/11,98), Project Zomboid 4/8 GB (7,98/11,98), Factorio 4 GB (7,98), Garry's Mod configurator (7,98). All others end on ,99 exactly. Full table in GAMES.md.

## Migrations

- `2026_11_30_000140_create_game_variants` – table `nx_game_variants`
- `2026_11_30_000141_add_game_variant_to_orders_and_services` – `nx_order_items.game_variant_id`, `game_variant_name`; `nx_services.game_variant_id`, `game_variant_name` (FK `ON DELETE SET NULL`)
- `2026_11_30_000142_create_game_software_changes` – table `nx_game_software_changes`

## Routes (`config/routes/games.php`)

- `GET /admin/games/preset`, `POST /admin/games/preset/preview`, `POST /admin/games/preset/import` (products.view group; controller requires products.manage)
- `POST /admin/games/{id}/variants`, `POST /admin/games/{id}/variants/sync` (products.manage, re-checked); loading the eggs: `GET /admin/games/{id}?software=load&software_integration=…&software_nest=…&software_search=…`
- `GET|POST /services/{id}/software` (auth, verified; owner/team member with services.manage and owner's group may manage services)
- `GET|POST /admin/services/{id}/software` (permission services.manage)

## Settings, permissions, scheduler

- No new settings or permissions (products.manage / services.manage / services.view reused).
- No new scheduler task: the existing `live.tasks` follows the reinstall (task kind `software_change` in `nx_service_tasks`).
- New queue job `game.software_change` (`Nebrix\Game\SoftwareChangeJob`, registered in `src/Provisioning/JobRegistry.php`).
- New CLI command `games:import-preset` (`config/commands.php`).
- Audit actions: `game.variants_saved`, `game.variants_synced`, `game.preset_imported`, `service.software_change_requested`, `service.software_changed`.

## Shared files touched (small additions)

`config/commands.php`, `src/Provisioning/JobRegistry.php`, `resources/views/layouts/website.twig` (script `game-software.js`), `src/Billing/OrderService.php`, `src/Catalog/ProductCategory.php` (order option `server_software`), `src/Controller/Customer/StoreController.php`, `src/Controller/Customer/CartController.php`, `src/Provisioning/ProvisioningService.php`, `src/Provisioning/PterodactylProvisioner.php`, `src/Service/ServiceRepository.php`, `src/Service/ServiceChangeService.php`, `src/Website/WebsiteCatalog.php`, `src/Website/CatalogCache.php`, `src/Live/Mods/ModInstaller.php`, `src/Live/TrackedTasks.php`, `src/Live/TaskProgress.php`, `src/Live/GameServerPanel.php`, `src/Controller/Admin/ServiceController.php`, `src/Marketing/ImageVariants.php` (palette fix), `src/Game/GameImageStore.php` (`localFiles()`), templates of the store, cart, website cards, service pages, admin service/order pages, `resources/views/live/_game_form.twig`, `public/assets/css/games.css`.

## Mail templates

None.

## Tested only against fakes

Pterodactyl Application API (egg listings 1.x/2.x incl. errors, locations, server create, startup PATCH, reinstall, server status) via `tests/Support/FakePterodactyl.php` on `FakeHttp`; no real panel, Wings or game server was contacted. Modrinth is not contacted by these features. Demo screenshots used a local fake panel (scratchpad only).

## Limitations

- Changing the software reinstalls the server; file survival depends on the egg install script. Mods installed through the panel stay listed after a change.
- Variants are per panel (integration); the REST API accepts `options.server_software` but does not list variants.
- x,98 € instead of x,99 € for the four unreachable prices (see above).
- Preset covers are generated placeholders – replace with licensed artwork.
- ADMIN_GUIDE pointer to GAMES.md is left to the lead.
