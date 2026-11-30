<?php

declare(strict_types=1);

/*
 * Game catalog preset ("Spielkatalog-Vorlage"): games with German texts,
 * placeholder covers (resources/games/covers/<slug>.png), status query,
 * mod settings, the Pterodactyl eggs to look for and the products with
 * their prices. Imported by Admin → Games → "Import preset" or
 * `bin/nebrix games:import-preset` (Nebrix\Game\PresetImporter); nothing
 * that exists is overwritten. See DOCUMENTATION/GAMES.md.
 *
 * Prices are GROSS monthly prices in cents incl. the VAT rate below; the
 * importer stores net prices (gross / 1.19, rounded to the cent) and
 * checks the gross price the website shows. Some ",99" prices cannot be
 * shown with 19 % VAT and whole-cent net prices (e.g. 8,99 €): the
 * importer then uses the next lower price and marks it in the preview.
 *
 * packages: [memory GB, gross price (cents), CPU cores, disk GB, backups, databases, additional ports]
 * eggs: server software variants – the first panel egg whose normalised
 *   name equals one of the aliases (lowercase, apostrophes removed, other
 *   characters → spaces, the words "server", "dedicated" and "egg" ignored).
 * configurator: maximum values; the included values and the base price are
 *   those of the smallest package (+ configurator.base_extra), the price per
 *   additional GB of memory is per game, the other units are global (gross).
 */
return [
    'version' => 1,
    'currency' => 'EUR',
    'tax_rate_bp' => 1900,
    // Additional billing cycles: discount in basis points (500 = −5 %).
    'billing_cycles' => ['quarterly' => 500, 'annually' => 1000],
    'configurator' => [
        // Gross prices (cents) of one more unit; the base costs the smallest package plus base_extra.
        'base_extra' => 100,
        'core' => 100,
        'disk_step_gb' => 10,
        'disk_step' => 30,
        'backup' => 30,
        'database' => 20,
        'port' => 40,
    ],
    'features' => "# Leistung\nAktuelle AMD-Ryzen-Prozessoren\nNVMe-SSD-Speicher\nDDoS-Schutz\n# Verwaltung\nWebinterface mit Live-Konsole\nBackups per Klick\nSofort einsatzbereit",
    'startup_notes' => 'Der erste Start lädt die Serverdateien herunter und kann einige Minuten dauern.',
    'games' => [
        [
            'slug' => 'minecraft',
            'name' => 'Minecraft (Java)',
            'product_name' => 'Minecraft',
            'short_description' => 'Ihr eigener Minecraft-Server für die Java Edition – mit Vanilla, Paper, Forge, Fabric und mehr. Plugins und Mods installieren Sie per Klick.',
            'description' => "## Minecraft-Server für Ihre Community\nSpielen Sie mit Freunden auf Ihrer eigenen Welt – vom klassischen Survival bis zum großen Modpack.\n\n- **Server-Software nach Wahl:** Vanilla, Paper, Purpur, Forge, Fabric oder ein Proxy wie Velocity\n- **Plugins und Mods per Klick** aus Modrinth installieren\n- **Software später wechseln** – direkt im Kundenbereich\n- Backups, Datenbanken und eigene Ports inklusive",
            'query' => ['protocol' => 'minecraft', 'offset' => 0],
            'mods' => ['enabled' => true, 'loader' => 'paper'],
            'features_extra' => "\n# Minecraft\nMods & Plugins per Klick\nServer-Software jederzeit wechselbar",
            'eggs' => [
                ['name' => 'Paper', 'description' => 'Schnell und stabil, mit Plugins (Bukkit/Spigot).', 'aliases' => ['paper', 'papermc', 'paper minecraft', 'minecraft paper'], 'loader' => 'paper', 'default' => true],
                ['name' => 'Vanilla', 'description' => 'Das Original von Mojang – ohne Mods und Plugins.', 'aliases' => ['vanilla minecraft', 'minecraft vanilla', 'vanilla', 'minecraft java', 'minecraft']],
                ['name' => 'Purpur', 'description' => 'Paper mit vielen zusätzlichen Einstellungen.', 'aliases' => ['purpur', 'purpurmc', 'purpur minecraft'], 'loader' => 'purpur'],
                ['name' => 'Spigot', 'description' => 'Der Klassiker für Bukkit- und Spigot-Plugins.', 'aliases' => ['spigot', 'spigotmc', 'spigot minecraft'], 'loader' => 'spigot'],
                ['name' => 'Fabric', 'description' => 'Leichtgewichtige Mods mit Fabric.', 'aliases' => ['fabric', 'fabric minecraft', 'fabricmc', 'minecraft fabric'], 'loader' => 'fabric', 'min_memory_gb' => 4],
                ['name' => 'Forge', 'description' => 'Für Modpacks und Mods mit Forge.', 'aliases' => ['forge minecraft', 'minecraft forge', 'forge', 'forge enhanced'], 'loader' => 'forge', 'min_memory_gb' => 6],
                ['name' => 'NeoForge', 'description' => 'Der moderne Nachfolger von Forge für aktuelle Modpacks.', 'aliases' => ['neoforge', 'neoforged', 'neoforge minecraft', 'minecraft neoforge'], 'loader' => 'neoforge', 'min_memory_gb' => 6],
                ['name' => 'Sponge', 'description' => 'Plugins über die Sponge-API.', 'aliases' => ['sponge', 'sponge spongevanilla', 'spongevanilla', 'sponge vanilla', 'spongeforge']],
                ['name' => 'BungeeCord', 'description' => 'Proxy, der mehrere Minecraft-Server verbindet.', 'aliases' => ['bungeecord', 'bungee cord', 'bungee', 'waterfall'], 'loader' => 'bungeecord'],
                ['name' => 'Velocity', 'description' => 'Moderner, schneller Proxy für mehrere Server.', 'aliases' => ['velocity', 'velocity proxy', 'velocitypowered'], 'loader' => 'velocity'],
            ],
            'packages' => [[4, 499, 2, 20, 2, 1, 0], [8, 899, 3, 40, 3, 2, 1], [12, 1299, 4, 60, 4, 2, 1], [16, 1699, 4, 80, 5, 3, 2]],
            'configurator' => ['max_memory_gb' => 24, 'memory_gb' => 110, 'max_cores' => 6, 'max_disk_gb' => 120, 'max_backups' => 10, 'max_databases' => 5, 'max_ports' => 3],
        ],
        [
            'slug' => 'rust',
            'name' => 'Rust',
            'product_name' => 'Rust',
            'short_description' => 'Überleben, bauen, raiden: Ihr eigener Rust-Server mit genug Leistung für große Karten und volle Server.',
            'description' => "## Rust-Server mit Leistungsreserven\nRust braucht viel Arbeitsspeicher und schnelle Prozessoren – unsere Pakete sind genau darauf ausgelegt.\n\n- Kartengröße, Spielerzahl und Wipes selbst bestimmen\n- Oxide/uMod-Plugins im Webinterface verwalten\n- RCON und zusätzliche Ports inklusive",
            'query' => ['protocol' => 'source', 'offset' => 0],
            'eggs' => [['name' => 'Rust', 'aliases' => ['rust', 'rust vanilla', 'rust oxide', 'rust umod', 'rust carbon'], 'default' => true]],
            'packages' => [[8, 1299, 3, 40, 2, 1, 1], [12, 1799, 4, 60, 3, 1, 1], [16, 2299, 6, 80, 4, 2, 2]],
            'configurator' => ['max_memory_gb' => 24, 'memory_gb' => 140, 'max_cores' => 8, 'max_disk_gb' => 120, 'max_backups' => 10, 'max_databases' => 3, 'max_ports' => 3],
        ],
        [
            'slug' => 'satisfactory',
            'name' => 'Satisfactory',
            'product_name' => 'Satisfactory',
            'short_description' => 'Fabriken im Koop bauen: dedizierter Satisfactory-Server, der rund um die Uhr für Ihre Gruppe läuft.',
            'description' => "## Satisfactory gemeinsam spielen\nIhre Fabrik läuft weiter, auch wenn der Host offline ist.\n\n- Dedizierter Server für Ihre Koop-Gruppe\n- Spielstände sichern und wiederherstellen\n- Genug Arbeitsspeicher auch für große Fabriken",
            'eggs' => [['name' => 'Satisfactory', 'aliases' => ['satisfactory'], 'default' => true]],
            'packages' => [[8, 1299, 3, 30, 2, 0, 1], [12, 1799, 4, 40, 3, 0, 1], [16, 2299, 6, 50, 4, 0, 1]],
            'configurator' => ['max_memory_gb' => 24, 'memory_gb' => 140, 'max_cores' => 8, 'max_disk_gb' => 80, 'max_backups' => 10, 'max_databases' => 0, 'max_ports' => 3],
        ],
        [
            'slug' => 'team-fortress-2',
            'name' => 'Team Fortress 2',
            'product_name' => 'Team Fortress 2',
            'short_description' => 'Der Klassenshooter mit eigenem Server: eigene Maps, Spielmodi und Regeln für Ihre Community.',
            'description' => "## Team Fortress 2 nach Ihren Regeln\nBetreiben Sie Ihren eigenen TF2-Server mit Ihren Lieblingsmaps.\n\n- Eigene Maps, Configs und SourceMod-Plugins\n- Spielerstatus direkt im Kundenbereich\n- Schnelle Einrichtung über das Webinterface",
            'query' => ['protocol' => 'source', 'offset' => 0],
            'eggs' => [['name' => 'Team Fortress 2', 'aliases' => ['team fortress 2', 'tf2', 'teamfortress2', 'team fortress'], 'default' => true]],
            'packages' => [[2, 499, 1, 15, 2, 1, 0], [4, 799, 2, 25, 3, 1, 1]],
        ],
        [
            'slug' => 'ark-survival-evolved',
            'name' => 'ARK: Survival Evolved',
            'product_name' => 'ARK',
            'short_description' => 'Dinosaurier zähmen und Stämme gründen: ARK-Server mit viel Arbeitsspeicher für große Karten und Mods.',
            'description' => "## ARK-Server für Ihren Stamm\nARK ist anspruchsvoll – unsere Pakete bieten genug Arbeitsspeicher für große Karten und Mods.\n\n- Karten, Raten und Einstellungen frei wählen\n- Steam-Workshop-Mods nutzen\n- Regelmäßige Backups Ihrer Welt",
            'query' => ['protocol' => 'source', 'offset' => 0],
            'eggs' => [['name' => 'ARK: Survival Evolved', 'aliases' => ['ark survival evolved', 'ark se', 'ark', 'ark survival', 'ark evolved'], 'default' => true]],
            'packages' => [[8, 1399, 3, 60, 2, 0, 1], [12, 1899, 4, 80, 3, 0, 2], [16, 2499, 6, 100, 4, 0, 2]],
            'configurator' => ['max_memory_gb' => 24, 'memory_gb' => 155, 'max_cores' => 8, 'max_disk_gb' => 150, 'max_backups' => 10, 'max_databases' => 0, 'max_ports' => 3],
        ],
        [
            'slug' => 'garrys-mod',
            'name' => "Garry's Mod",
            'product_name' => "Garry's Mod",
            'short_description' => "Sandbox ohne Grenzen: Garry's-Mod-Server für TTT, DarkRP, Prop Hunt und eigene Spielmodi.",
            'description' => "## Garry's Mod mit eigenem Server\nVon Trouble in Terrorist Town bis DarkRP – betreiben Sie Ihren Lieblingsspielmodus.\n\n- Workshop-Kollektionen und Addons nutzen\n- MySQL-Datenbanken für Spielmodi inklusive\n- Spielerstatus direkt im Kundenbereich",
            'query' => ['protocol' => 'source', 'offset' => 0],
            'eggs' => [['name' => "Garry's Mod", 'aliases' => ['garrys mod', 'gmod', 'garrysmod', 'garry s mod'], 'default' => true]],
            'packages' => [[4, 699, 2, 20, 2, 1, 0], [6, 999, 3, 30, 3, 2, 1], [8, 1299, 4, 50, 4, 3, 1]],
            'configurator' => ['max_memory_gb' => 12, 'memory_gb' => 165, 'max_cores' => 6, 'max_disk_gb' => 80, 'max_backups' => 10, 'max_databases' => 5, 'max_ports' => 3],
        ],
        [
            'slug' => 'counter-strike-2',
            'name' => 'Counter-Strike 2',
            'product_name' => 'Counter-Strike 2',
            'short_description' => 'Eigener CS2-Server für Training, Ligaspiele und Community-Abende – mit eigenen Maps und Configs.',
            'description' => "## Counter-Strike 2 auf Ihrem Server\nTrainieren Sie mit Ihrem Team oder bauen Sie eine Community auf.\n\n- Eigene Configs, Maps und Spielmodi\n- Spielerstatus und Ping im Kundenbereich\n- Genug Speicher für die große Installation",
            'query' => ['protocol' => 'source', 'offset' => 0],
            'eggs' => [['name' => 'Counter-Strike 2', 'aliases' => ['counter strike 2', 'cs2', 'counterstrike 2', 'counter strike2'], 'default' => true]],
            'packages' => [[4, 799, 2, 60, 2, 1, 0], [8, 1199, 3, 80, 3, 1, 1]],
        ],
        [
            'slug' => 'valheim',
            'name' => 'Valheim',
            'product_name' => 'Valheim',
            'short_description' => 'Wikinger-Abenteuer mit Freunden: Ihre Valheim-Welt ist rund um die Uhr erreichbar.',
            'description' => "## Valheim für Ihre Wikinger\nIhre Welt läuft weiter, auch wenn der Host nicht online ist.\n\n- Passwortgeschützter Server für Ihre Gruppe\n- Mods mit BepInEx möglich\n- Welten sichern und wiederherstellen",
            'query' => ['protocol' => 'source', 'offset' => 1],
            'eggs' => [['name' => 'Valheim', 'aliases' => ['valheim', 'valheim plus', 'valheim bepinex'], 'default' => true]],
            'packages' => [[4, 799, 2, 15, 2, 0, 1], [8, 1199, 3, 25, 3, 0, 1]],
        ],
        [
            'slug' => 'palworld',
            'name' => 'Palworld',
            'product_name' => 'Palworld',
            'short_description' => 'Pals fangen, Basen bauen, gemeinsam überleben: Palworld-Server für Ihre Gruppe.',
            'description' => "## Palworld gemeinsam erleben\nEin dedizierter Server für bis zu 32 Spieler mit Ihren eigenen Einstellungen.\n\n- Raten, Schwierigkeit und Spielerzahl festlegen\n- Viel Arbeitsspeicher für große Basen\n- Backups Ihrer Welt per Klick",
            'eggs' => [['name' => 'Palworld', 'aliases' => ['palworld'], 'default' => true]],
            'packages' => [[8, 1299, 3, 30, 2, 0, 1], [16, 2199, 4, 50, 4, 0, 1]],
            'configurator' => ['max_memory_gb' => 24, 'memory_gb' => 125, 'max_cores' => 6, 'max_disk_gb' => 80, 'max_backups' => 10, 'max_databases' => 0, 'max_ports' => 3],
        ],
        [
            'slug' => 'project-zomboid',
            'name' => 'Project Zomboid',
            'product_name' => 'Project Zomboid',
            'short_description' => 'Überleben in der Zombie-Apokalypse: Project-Zomboid-Server mit Mods aus dem Workshop.',
            'description' => "## Project Zomboid im Mehrspieler\nWie lange überlebt Ihre Gruppe in Knox County?\n\n- Steam-Workshop-Mods einbinden\n- Sandbox-Einstellungen frei anpassen\n- Regelmäßige Backups Ihres Spielstands",
            'eggs' => [['name' => 'Project Zomboid', 'aliases' => ['project zomboid', 'zomboid', 'projectzomboid'], 'default' => true]],
            'packages' => [[4, 799, 2, 20, 2, 0, 1], [8, 1199, 3, 30, 3, 1, 1]],
        ],
        [
            'slug' => '7-days-to-die',
            'name' => '7 Days to Die',
            'product_name' => '7 Days to Die',
            'short_description' => 'Bauen, plündern, die Blutmond-Horde überstehen: 7-Days-to-Die-Server für Ihre Gruppe.',
            'description' => "## 7 Days to Die mit eigenem Server\nBereiten Sie sich gemeinsam auf die nächste Horde vor.\n\n- Eigene Welten und Einstellungen\n- Mods und Overhaul-Modpacks möglich\n- Spielerstatus direkt im Kundenbereich",
            'query' => ['protocol' => 'source', 'offset' => 0],
            'eggs' => [['name' => '7 Days to Die', 'aliases' => ['7 days to die', 'seven days to die', '7dtd', '7 days 2 die'], 'default' => true]],
            'packages' => [[8, 1299, 3, 30, 2, 0, 1], [12, 1799, 4, 40, 3, 0, 2]],
        ],
        [
            'slug' => 'terraria',
            'name' => 'Terraria',
            'product_name' => 'Terraria',
            'short_description' => 'Graben, bauen, Bosse besiegen: Terraria-Server mit Vanilla, TShock oder tModLoader.',
            'description' => "## Terraria mit Freunden\nIhre Welt ist immer online – auch wenn Sie nicht spielen.\n\n- Vanilla, TShock oder tModLoader\n- Welten hochladen und sichern\n- Schon mit kleinen Paketen flüssig spielbar",
            'eggs' => [
                ['name' => 'Vanilla', 'description' => 'Das Originalspiel ohne Mods.', 'aliases' => ['terraria vanilla', 'vanilla terraria', 'terraria'], 'default' => true],
                ['name' => 'TShock', 'description' => 'Mit Rechteverwaltung und Server-Plugins.', 'aliases' => ['tshock', 'terraria tshock', 'tshock terraria']],
                ['name' => 'tModLoader', 'description' => 'Für Terraria-Mods aus dem Workshop.', 'aliases' => ['tmodloader', 'tmodloader terraria', 'terraria tmodloader'], 'min_memory_gb' => 4],
            ],
            'packages' => [[2, 399, 1, 10, 2, 0, 0], [4, 599, 2, 15, 3, 0, 1]],
        ],
        [
            'slug' => 'factorio',
            'name' => 'Factorio',
            'product_name' => 'Factorio',
            'short_description' => 'Die Fabrik muss wachsen: Factorio-Server für gemeinsames Bauen, rund um die Uhr erreichbar.',
            'description' => "## Factorio im Mehrspieler\nBauen Sie gemeinsam an einer Fabrik, die nie stillsteht.\n\n- Mods aus dem offiziellen Mod-Portal\n- Spielstände sichern und wiederherstellen\n- Stabile Leistung auch für große Fabriken",
            'eggs' => [['name' => 'Factorio', 'aliases' => ['factorio', 'factorio headless'], 'default' => true]],
            'packages' => [[2, 499, 1, 10, 2, 0, 0], [4, 799, 2, 15, 3, 0, 1]],
        ],
        [
            'slug' => 'enshrouded',
            'name' => 'Enshrouded',
            'product_name' => 'Enshrouded',
            'short_description' => 'Survival-Abenteuer im Nebel: Enshrouded-Server für bis zu 16 Spieler.',
            'description' => "## Enshrouded gemeinsam erkunden\nBauen Sie Ihre Basis und erkunden Sie Embervale mit bis zu 16 Spielern.\n\n- Passwortgeschützter Server für Ihre Gruppe\n- Ihre Welt läuft rund um die Uhr\n- Backups Ihrer Spielstände per Klick",
            'eggs' => [['name' => 'Enshrouded', 'aliases' => ['enshrouded'], 'default' => true]],
            'packages' => [[8, 1299, 3, 30, 2, 0, 1], [16, 2199, 4, 50, 4, 0, 1]],
            'configurator' => ['max_memory_gb' => 24, 'memory_gb' => 125, 'max_cores' => 6, 'max_disk_gb' => 80, 'max_backups' => 10, 'max_databases' => 0, 'max_ports' => 3],
        ],
        [
            'slug' => 'unturned',
            'name' => 'Unturned',
            'product_name' => 'Unturned',
            'short_description' => 'Zombie-Survival mit Freunden: Unturned-Server mit eigenen Karten und Plugins.',
            'description' => "## Unturned mit eigenem Server\nÜberleben Sie gemeinsam – mit Ihren Regeln.\n\n- Workshop-Karten und Mods nutzen\n- Plugins mit RocketMod oder OpenMod\n- Schon mit kleinen Paketen flüssig spielbar",
            'query' => ['protocol' => 'source', 'offset' => 1],
            'eggs' => [['name' => 'Unturned', 'aliases' => ['unturned', 'unturned rocketmod', 'unturned openmod'], 'default' => true]],
            'packages' => [[2, 399, 1, 10, 2, 0, 1], [4, 599, 2, 15, 3, 1, 1]],
        ],
        [
            'slug' => 'dont-starve-together',
            'name' => "Don't Starve Together",
            'product_name' => "Don't Starve Together",
            'short_description' => "Gemeinsam nicht verhungern: Don't-Starve-Together-Server, der auch ohne Host weiterläuft.",
            'description' => "## Don't Starve Together im Team\nIhre Welt läuft weiter – auch wenn niemand online ist.\n\n- Mods aus dem Steam-Workshop\n- Welteinstellungen nach Ihren Wünschen\n- Backups Ihrer Spielstände per Klick",
            'eggs' => [['name' => "Don't Starve Together", 'aliases' => ['dont starve together', 'don t starve together', 'dst'], 'default' => true]],
            'packages' => [[2, 399, 1, 10, 2, 0, 1], [4, 599, 2, 15, 3, 0, 1]],
        ],
    ],
];
