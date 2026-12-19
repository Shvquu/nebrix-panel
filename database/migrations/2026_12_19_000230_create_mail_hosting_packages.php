<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * E-mail hosting with mailcow (DOCUMENTATION/INTEGRATIONS.md, "mailcow"):
 * four fixed packages of the new product category "mail" (no configurator).
 *
 * The packages are created hidden and without an integration: once a
 * mailcow integration exists, staff assign it in Admin → Products and make
 * the packages visible. Prices are net, monthly; the tax rate is the one
 * most products already use (19 % when there are none).
 *
 * Additive only: existing packages (same slug) are left alone, so running
 * the migration again or after staff changed the packages changes nothing.
 */
return new class implements Migration {
    private const PACKAGES = [
        [
            'slug' => 'mail-s',
            'name' => 'Mail S',
            'description' => 'Der Einstieg für Ihre eigene E-Mail-Adresse mit Ihrer Domain.',
            'price' => 149,
            'config' => ['mailboxes' => 2, 'aliases' => 10, 'quota_gb' => 10],
        ],
        [
            'slug' => 'mail-m',
            'name' => 'Mail M',
            'description' => 'Für Familien, Vereine und kleine Teams.',
            'price' => 349,
            'config' => ['mailboxes' => 10, 'aliases' => 50, 'quota_gb' => 50],
        ],
        [
            'slug' => 'mail-l',
            'name' => 'Mail L',
            'description' => 'Für Unternehmen mit mehreren Abteilungen.',
            'price' => 699,
            'config' => ['mailboxes' => 25, 'aliases' => 150, 'quota_gb' => 150],
        ],
        [
            'slug' => 'mail-xl',
            'name' => 'Mail XL',
            'description' => 'Für große Teams mit viel Speicherbedarf.',
            'price' => 1499,
            'config' => ['mailboxes' => 100, 'aliases' => 500, 'quota_gb' => 500],
        ],
    ];

    public function up(Connection $db): void
    {
        $taxRate = $db->fetchValue('SELECT `tax_rate_bp` FROM `nx_products` GROUP BY `tax_rate_bp` ORDER BY COUNT(*) DESC, `tax_rate_bp` DESC LIMIT 1');
        $taxRate = $taxRate !== null ? (int) $taxRate : 1900;
        $now = gmdate('Y-m-d H:i:s');

        foreach (self::PACKAGES as $sort => $package) {
            if ($db->fetchValue('SELECT `id` FROM `nx_products` WHERE `slug` = ?', [$package['slug']]) !== null) {
                continue;
            }
            $config = $package['config'];
            $features = implode("\n", [
                $config['mailboxes'] === 1 ? '1 Postfach' : $config['mailboxes'] . ' Postfächer',
                $config['quota_gb'] . ' GB Speicher für alle Postfächer',
                $config['aliases'] . ' Aliasse und Weiterleitungen',
                'Eigene Domain (1 Domain)',
                'Webmail, Kalender und Kontakte (SOGo)',
                'IMAP, POP3 und SMTP mit SSL/TLS',
                'Spam- und Virenschutz, DKIM',
            ]);
            $id = $db->insert('nx_products', [
                'category' => 'mail',
                'name' => $package['name'],
                'slug' => $package['slug'],
                'description' => $package['description'],
                'features' => $features,
                'price' => $package['price'],
                'setup_fee' => 0,
                'currency' => 'EUR',
                'billing_cycle' => 'monthly',
                'tax_rate_bp' => $taxRate,
                'stock' => null,
                'is_visible' => 0,
                'is_active' => 1,
                'auto_provision' => 1,
                'integration_id' => null,
                'provisioning_config' => json_encode($config, JSON_THROW_ON_ERROR),
                'sort_order' => ($sort + 1) * 10,
                'upgrade_group' => 'mail',
                'website_line' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->insert('nx_product_price_history', ['product_id' => $id, 'price' => $package['price'], 'recorded_at' => $now]);
        }
    }
};
