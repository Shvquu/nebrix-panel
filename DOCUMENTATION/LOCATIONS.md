# Locations (data centres)

Servers and services can be offered in several data centres – for example a
KVM server in **Helsinki, Finland** next to the one in Falkenstein, Germany.
Customers choose the location when they order; the service is created there.
Products without locations are ordered exactly as before.

## Setting up

1. **Admin → Sales → Locations**: create the data centres (name shown to
   customers, country, optional city and description, unique code such as
   `hel1`, sort order, active). The country is chosen from a list of ISO
   codes; the shop shows its flag and its name in the customer's language.
2. **Admin → Products → product → Locations** (button in the
   *Provisioning* card): tick the locations the product is offered in and,
   per location, optionally
   - another **integration** of the same type (e.g. a second Proxmox
     cluster, Plesk server, Pterodactyl panel, TeamSpeak or Nextcloud
     instance in Finland) – empty = the product's integration;
   - **placement values** that replace the product's values in that location
     (empty = the product's value):

     | Category | Values a location can set |
     |---|---|
     | VPS/KVM | node, storage, template VMID, bridge, IPv4/IPv6 pool, backup storage |
     | LXC | node, storage, OS template, bridge, IPv4/IPv6 pool, backup storage |
     | Dedicated (Hetzner) | Hetzner location (e.g. `HEL1`) |
     | Webhosting (Plesk) | service plan |
     | Game server (Pterodactyl) | location ID (node location) |
     | Nextcloud | group |
     | TeamSpeak | only the integration |

     Resources (cores, memory, disk, slots …), configurator limits and
     prices are never taken from a location.
   - a **sort order**; the first location is preselected in the shop.

Domains have no locations.

### Prices and taxes

A product costs the same in every location. For a location with other
prices (e.g. more expensive hardware abroad) create a separate product and
offer only that location in it. VAT is calculated as before from the
customer's tax situation (domestic rate, EU reverse charge, OSS); the country
of the data centre does not change it.

### Game servers

The server software (eggs) of a game belongs to the Pterodactyl panel of the
product. A game server package therefore uses the product's panel in every
location and sets the **location ID** of the node location instead. For
another panel, create a separate product.

### Game server locations from Pterodactyl

Instead of assigning locations to every game server product by hand, switch
on **Admin → Sales → Locations → Game server locations from Pterodactyl**
(*Switch on and synchronise*; setting `locations.pterodactyl_sync`, off by
default). Class `Nebrix\Catalog\Location\PterodactylLocationSync`,
scheduler task `locations.pterodactyl` (hourly) and *Synchronise now*:

- For every enabled Pterodactyl integration it reads the locations and the
  nodes of the panel. Each panel location becomes a location here once
  (`nx_locations.integration_id` + `external_id`, code
  `ptero<integration>-<short>`, name = description or short code, country
  from the short code such as `de-fsn` / `fi-hel` / `nl1`, else Germany).
  Name, country, city, description, order and *active* are the admin's
  afterwards – the synchronisation never overwrites them; an inactive
  location is not offered.
- Every game server product of that panel (not archived) offers each panel
  location with at least one node **outside maintenance mode**, with the
  panel location as placement value (`location_id`), marked
  `nx_product_locations.is_auto`. New products get their locations at the
  next run.
- A location that loses its last usable node or disappears from the panel
  is no longer offered (assignment inactive); orders and services keep it.
  It is offered again when a node becomes usable.
- Saving a product's locations by hand takes the product over: the
  synchronisation leaves it alone (`is_auto = 0`). The product's location
  page offers *Take over from Pterodactyl again*.
- An unreachable panel is reported (flash message, scheduler result) and
  its offers stay unchanged.
- Audit log: `locations.pterodactyl_sync` (switched on/off),
  `locations.pterodactyl_synced`, `product.locations_automatic`.
- Migration `2026_12_18_000210_pterodactyl_locations` (additive).

## Ordering

- The shop cards list the locations with their flags; the order page shows
  a choice of the locations (radio cards with name, country and
  description). The choice is kept in the cart and can be preselected with
  `?location=<ID>` (e.g. from the website).
- The order service accepts only a location the product offers (assignment
  and location active) and uses the first one without a choice. Unknown,
  inactive or foreign IDs and a location for a product without locations are
  refused (`OrderService::prepareLine()`, `LocationChoice::resolve()`).
- The provisioner's order precheck (e.g. free IP addresses, Hetzner
  availability) checks the product as it is set up in the chosen location.
- At the checkout the choice is checked again with the products locked: a
  location withdrawn in the meantime cancels the checkout with a message –
  the order is never moved to another data centre.
- The order item keeps the location and its name as ordered
  (`location_id`, `location_name`, e.g. "Helsinki (Finland)" in the
  customer's language), and the item text on the order and the invoice says
  "Location: …".

## Services

- `ProvisioningService::createService()` creates the service with the
  location's integration and the product configuration with the location's
  placement values; the service keeps `location_id` and `location_name`.
  The location is shown in the customer's and the staff's service view and
  in the REST API.
- If the ordered location was removed from the product before the service
  was created (only possible for locations that were never ordered before,
  see below), the service is created with the product's values, is **not**
  provisioned automatically, and its last error says so – staff set it up
  by hand.
- **Package changes** stay in the location: only packages that offer the
  service's location through the same integration are offered (customers and
  staff); the service keeps its placement values. Services without a
  location switch as before.

## Changing and removing locations

- Unticking a location of a product that was **ordered** keeps the
  assignment inactive: it is no longer offered, but existing orders and
  services keep their integration and placement values. Locations that were
  never ordered are removed from the product.
- Deactivating a location hides it everywhere; services keep running.
- A location can only be deleted when no product offers it. Orders and
  services keep its name; IP pools used by a location cannot be deleted.
- Renaming a location does not change orders, invoices or services.

## Permissions and audit

Viewing needs `products.view`, every change `products.manage`. Audit log
entries: `location.created`, `location.updated`, `location.deleted`,
`product.locations_updated`.

## REST API

- `GET /products` and `GET /products/{id}` contain `locations`
  (`id`, `code`, `name`, `city`, `country`) and, when there are any, the
  order option `location`.
- `POST /orders` takes `options.location` (location ID; empty = the first).
- Order items and services contain `location` (`id`, `name`) or `null`.

## Database

Migration `2026_12_10_000190_create_locations` (additive):

- `nx_locations` – the data centres.
- `nx_product_locations` – product × location with `integration_id`,
  `provisioning_config` (placement values), `is_active`, `sort_order`.
- `nx_order_items.location_id` / `location_name` and
  `nx_services.location_id` / `location_name` – the location as ordered.

## Code

- `src/Catalog/Location/LocationRepository.php` – locations and assignments.
- `src/Catalog/Location/LocationChoice.php` – validation of the choice,
  `PLACEMENT_KEYS`, `effectiveProduct()`.
- `src/Catalog/Location/Countries.php` – country list, names and flags.
- `src/Controller/Admin/LocationController.php` – administration.
- Tests: `tests/Feature/Catalog/LocationTest.php`.
