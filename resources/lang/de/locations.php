<?php

declare(strict_types=1);

/*
 * German texts of the locations (data centres): Admin → Locations, the
 * locations of a product, the location choice of the shop and the country
 * names (Nebrix\Catalog\Location\Countries).
 */
return [
    // Order, cart, services
    'Choose one of the offered locations.' => 'Wählen Sie einen der angebotenen Standorte.',
    'The location you chose is no longer available. Please check your order.' => 'Der gewählte Standort ist nicht mehr verfügbar. Bitte prüfen Sie Ihre Bestellung.',
    'Location: :name' => 'Standort: :name',
    'ID of one of the locations; empty = the first one.' => 'ID eines der Standorte; leer = der erste.',
    'The ordered location is no longer assigned to the product. Check the service configuration and set the service up by hand.' => 'Der bestellte Standort ist dem Produkt nicht mehr zugeordnet. Prüfen Sie die Konfiguration des Dienstes und richten Sie ihn von Hand ein.',

    // Admin → Locations
    'Data centres customers can choose when they order, e.g. a server in Finland. Assign them to products on the product page (Locations).' => 'Rechenzentren, die Kunden bei der Bestellung wählen können, z. B. einen Server in Finnland. Ordnen Sie sie auf der Produktseite (Standorte) den Produkten zu.',
    'Country' => 'Land',
    'No locations yet.' => 'Noch keine Standorte.',
    'Products without locations are ordered as before.' => 'Produkte ohne Standorte werden wie bisher bestellt.',
    'Delete this location? Orders and services keep its name.' => 'Diesen Standort löschen? Bestellungen und Dienste behalten seinen Namen.',
    'Edit location' => 'Standort bearbeiten',
    'New location' => 'Neuer Standort',
    'Shown to customers, e.g. "Helsinki" or "Falkenstein".' => 'Wird Kunden angezeigt, z. B. „Helsinki“ oder „Falkenstein“.',
    'City (optional)' => 'Stadt (optional)',
    'Short unique name in lowercase letters, digits and dashes, e.g. "hel1".' => 'Kurzer eindeutiger Name aus Kleinbuchstaben, Ziffern und Bindestrichen, z. B. „hel1“.',
    'Shown in the shop below the location choice, e.g. the network or the latency.' => 'Wird im Shop unter der Standortwahl angezeigt, z. B. das Netzwerk oder die Latenz.',
    'Active (can be ordered)' => 'Aktiv (bestellbar)',
    'Inactive locations are no longer offered; existing services keep running there.' => 'Inaktive Standorte werden nicht mehr angeboten; bestehende Dienste laufen dort weiter.',
    'Location created. Assign it to products on their location page.' => 'Standort angelegt. Ordnen Sie ihn auf der Standortseite der Produkte zu.',
    'Location saved. Orders and services keep the name they were ordered with.' => 'Standort gespeichert. Bestellungen und Dienste behalten den Namen, mit dem sie bestellt wurden.',
    'Products still offer this location. Remove it from the products first or deactivate it.' => 'Produkte bieten diesen Standort noch an. Entfernen Sie ihn zuerst bei den Produkten oder deaktivieren Sie ihn.',
    'Location deleted. Orders and services keep its name.' => 'Standort gelöscht. Bestellungen und Dienste behalten seinen Namen.',
    'Choose a country from the list.' => 'Wählen Sie ein Land aus der Liste.',
    'Another location already uses this code.' => 'Ein anderer Standort verwendet diesen Code bereits.',

    // Admin → Products → Locations
    'Products of this category have no locations.' => 'Produkte dieser Kategorie haben keine Standorte.',
    'Customers choose one of the ticked locations when they order (the first one is preselected). The price is the same in every location – create a separate product for a location with other prices. Empty fields use the value of the product.' => 'Kunden wählen bei der Bestellung einen der angehakten Standorte (der erste ist vorausgewählt). Der Preis ist an jedem Standort gleich – legen Sie für einen Standort mit anderen Preisen ein eigenes Produkt an. Leere Felder verwenden den Wert des Produkts.',
    'Create the data centres under Sales → Locations first.' => 'Legen Sie die Rechenzentren zuerst unter Vertrieb → Standorte an.',
    'Create a location' => 'Standort anlegen',
    'Offered' => 'Angeboten',
    'No longer offered (ordered before)' => 'Nicht mehr angeboten (bereits bestellt)',
    'Ordered before – unticking keeps it for existing services' => 'Bereits bestellt – beim Abwählen bleibt er für bestehende Dienste erhalten',
    'Location inactive' => 'Standort inaktiv',
    '– product default –' => '– wie Produkt –',
    'Save locations' => 'Standorte speichern',
    'Locations of the product saved.' => 'Standorte des Produkts gespeichert.',
    'Game server packages use the panel of the product in every location. Set the location ID of another node instead, or create a separate product for another panel.' => 'Gameserver-Pakete verwenden an jedem Standort das Panel des Produkts. Tragen Sie stattdessen die Location-ID eines anderen Nodes ein oder legen Sie für ein anderes Panel ein eigenes Produkt an.',
    'Invalid value.' => 'Ungültiger Wert.',
    'This product is offered in :count locations. Their integration and placement values (e.g. node, storage) replace the values below for orders in that location.' => 'Dieses Produkt wird an :count Standorten angeboten. Deren Integration und Platzierungswerte (z. B. Node, Storage) ersetzen für Bestellungen an diesem Standort die Werte unten.',

    // Countries (ISO 3166-1)
    'United Arab Emirates' => 'Vereinigte Arabische Emirate', 'Austria' => 'Österreich', 'Australia' => 'Australien', 'Belgium' => 'Belgien',
    'Bulgaria' => 'Bulgarien', 'Brazil' => 'Brasilien', 'Canada' => 'Kanada', 'Switzerland' => 'Schweiz', 'Chile' => 'Chile', 'Cyprus' => 'Zypern',
    'Czechia' => 'Tschechien', 'Germany' => 'Deutschland', 'Denmark' => 'Dänemark', 'Estonia' => 'Estland', 'Spain' => 'Spanien',
    'Finland' => 'Finnland', 'France' => 'Frankreich', 'United Kingdom' => 'Vereinigtes Königreich', 'Greece' => 'Griechenland',
    'Hong Kong' => 'Hongkong', 'Croatia' => 'Kroatien', 'Hungary' => 'Ungarn', 'Ireland' => 'Irland', 'Israel' => 'Israel', 'India' => 'Indien',
    'Iceland' => 'Island', 'Italy' => 'Italien', 'Japan' => 'Japan', 'South Korea' => 'Südkorea', 'Lithuania' => 'Litauen',
    'Luxembourg' => 'Luxemburg', 'Latvia' => 'Lettland', 'Moldova' => 'Moldau', 'Malta' => 'Malta', 'Mexico' => 'Mexiko',
    'Netherlands' => 'Niederlande', 'Norway' => 'Norwegen', 'New Zealand' => 'Neuseeland', 'Poland' => 'Polen', 'Portugal' => 'Portugal',
    'Romania' => 'Rumänien', 'Serbia' => 'Serbien', 'Sweden' => 'Schweden', 'Singapore' => 'Singapur', 'Slovenia' => 'Slowenien',
    'Slovakia' => 'Slowakei', 'Türkiye' => 'Türkei', 'Taiwan' => 'Taiwan', 'Ukraine' => 'Ukraine', 'United States' => 'Vereinigte Staaten',
    'South Africa' => 'Südafrika',

    // Game server locations from Pterodactyl
    'Game server locations from Pterodactyl' => 'Gameserver-Standorte aus Pterodactyl',
    'When switched on, every location of your Pterodactyl panels that has a node outside maintenance mode becomes a location here, and every game server product of that panel offers it – you do not have to edit the products. The panel is checked every hour; new products get their locations at the next check.' => 'Wenn eingeschaltet, wird jede Location Ihrer Pterodactyl-Panels, die einen Node außerhalb des Wartungsmodus hat, hier zum Standort, und jedes Gameserver-Produkt dieses Panels bietet ihn an – Sie müssen die Produkte nicht bearbeiten. Das Panel wird stündlich abgefragt; neue Produkte erhalten ihre Standorte beim nächsten Abgleich.',
    'New locations get the name of the Pterodactyl location (description, else short code) and a country from the short code (e.g. "de-fsn", "fi-hel"; otherwise Germany). Change name, country, description and order here – the synchronisation does not overwrite them. Products whose locations you save by hand are left alone.' => 'Neue Standorte erhalten den Namen der Pterodactyl-Location (Beschreibung, sonst Kurzname) und ein Land aus dem Kurznamen (z. B. „de-fsn“, „fi-hel“; sonst Deutschland). Name, Land, Beschreibung und Reihenfolge ändern Sie hier – der Abgleich überschreibt sie nicht. Produkte, deren Standorte Sie von Hand speichern, bleiben unverändert.',
    'Synchronise now' => 'Jetzt abgleichen',
    'On' => 'An',
    'Switch off' => 'Ausschalten',
    'Switch on and synchronise' => 'Einschalten und abgleichen',
    'Stop taking over locations from Pterodactyl? Offers already created stay.' => 'Standorte nicht mehr aus Pterodactyl übernehmen? Bereits angelegte Angebote bleiben bestehen.',
    'Game server locations are no longer taken over from Pterodactyl. Offers already created stay until you change them.' => 'Gameserver-Standorte werden nicht mehr aus Pterodactyl übernommen. Bereits angelegte Angebote bleiben, bis Sie sie ändern.',
    'Pterodactyl could not be reached: :error' => 'Pterodactyl war nicht erreichbar: :error',
    ':panels panel(s) synchronised: :created new location(s), :offered offer(s) added, :withdrawn withdrawn.' => ':panels Panel(s) abgeglichen: :created neue(r) Standort(e), :offered Angebot(e) hinzugefügt, :withdrawn zurückgezogen.',
    'The locations of this product are taken over from Pterodactyl again.' => 'Die Standorte dieses Produkts werden wieder aus Pterodactyl übernommen.',
    'Automatic: this game server product offers every location of its Pterodactyl panel that has a usable node (Sales → Locations). Saving the form below takes the locations over by hand.' => 'Automatisch: Dieses Gameserver-Produkt bietet jede Location seines Pterodactyl-Panels mit nutzbarem Node an (Vertrieb → Standorte). Wenn Sie das Formular unten speichern, pflegen Sie die Standorte ab dann von Hand.',
    'Set by hand: the locations of this product are not taken over from Pterodactyl.' => 'Von Hand gepflegt: Die Standorte dieses Produkts werden nicht aus Pterodactyl übernommen.',
    'Take over from Pterodactyl again' => 'Wieder aus Pterodactyl übernehmen',
    'Take over game server locations from Pterodactyl' => 'Gameserver-Standorte aus Pterodactyl übernehmen',
];
