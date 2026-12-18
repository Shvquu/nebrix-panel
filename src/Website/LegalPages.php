<?php

declare(strict_types=1);

namespace Nebrix\Website;

use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;

/**
 * Imprint, privacy policy and terms and conditions as pages of the panel
 * (/impressum, /datenschutz, /agb; DOCUMENTATION/CONFIGURATION.md). The
 * texts are written in Markdown under Admin → Configuration → Legal texts.
 *
 * A page exists while its text is not empty. Its address then replaces the
 * external address of Settings → General (general.imprint_url …) wherever
 * the panel links to it; without a text the external address is used.
 */
final class LegalPages
{
    /** kind => [path, setting of the text, setting of the external address, title] */
    public const PAGES = [
        'imprint' => ['/impressum', 'legal.imprint_text', 'general.imprint_url', 'Imprint'],
        'privacy' => ['/datenschutz', 'legal.privacy_text', 'general.privacy_url', 'Privacy policy'],
        'terms' => ['/agb', 'legal.terms_text', 'general.terms_url', 'Terms and conditions'],
    ];

    public const MAX_LENGTH = 100000;

    /** Placeholders of imprintDraft(): a text that still contains one is not saved. */
    public const DRAFT_PLACEHOLDER = '/\[(Name bzw\. Firma|Straße und Hausnummer|PLZ und Ort|Inhaber bzw\. Geschäftsführer|E-Mail-Adresse|Umsatzsteuer-Identifikationsnummer[^\]]*)\]/u';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
    ) {
    }

    public static function isKind(string $kind): bool
    {
        return isset(self::PAGES[$kind]);
    }

    public static function path(string $kind): string
    {
        return self::PAGES[$kind][0];
    }

    public static function title(string $kind): string
    {
        return self::PAGES[$kind][3];
    }

    public function text(string $kind): string
    {
        return trim($this->settings->string(self::PAGES[$kind][1]));
    }

    public function exists(string $kind): bool
    {
        return $this->text($kind) !== '';
    }

    /** Where the panel links to: the own page, else the external address, else ''. */
    public function url(string $kind): string
    {
        return $this->exists($kind) ? self::path($kind) : $this->settings->string(self::PAGES[$kind][2]);
    }

    public function companyName(): string
    {
        return $this->settings->string('general.company_name');
    }

    /** When the text was last saved (UTC, Y-m-d H:i:s), or null. */
    public function updatedAt(string $kind): ?string
    {
        $value = $this->db->fetchValue('SELECT `updated_at` FROM `nx_settings` WHERE `key` = :k', ['k' => self::PAGES[$kind][1]]);

        return is_string($value) ? $value : null;
    }

    /**
     * A first draft of the imprint (§ 5 DDG) from the company details of
     * Settings → General, offered while no imprint is saved. It must be
     * checked and completed (e.g. register entry, managing directors).
     */
    public function imprintDraft(): string
    {
        $lines = ['## Angaben gemäß § 5 DDG', ''];
        $company = trim($this->settings->string('general.company_name'));
        $address = trim($this->settings->string('general.company_address'));
        $lines[] = $company !== '' ? $company . '  ' : '[Name bzw. Firma]  ';
        foreach ($address !== '' ? preg_split('/\R/', $address) ?: [] : ['[Straße und Hausnummer]', '[PLZ und Ort]'] as $line) {
            if (trim($line) !== '') {
                $lines[] = trim($line) . '  ';
            }
        }
        $lines[count($lines) - 1] = rtrim($lines[count($lines) - 1]);
        $lines[] = '';
        $lines[] = 'Vertreten durch: [Inhaber bzw. Geschäftsführer]';
        $lines[] = '';
        $lines[] = '## Kontakt';
        $lines[] = '';
        $email = trim($this->settings->string('general.company_email')) ?: trim($this->settings->string('general.support_email'));
        $phone = trim($this->settings->string('general.company_phone'));
        if ($phone !== '') {
            $lines[] = 'Telefon: ' . $phone . '  ';
        }
        $lines[] = 'E-Mail: ' . ($email !== '' ? $email : '[E-Mail-Adresse]');
        $taxId = trim($this->settings->string('general.company_tax_id'));
        $lines[] = '';
        $lines[] = '## Umsatzsteuer-ID';
        $lines[] = '';
        $lines[] = $taxId !== '' ? 'Umsatzsteuer-Identifikationsnummer gemäß § 27 a UStG: ' . $taxId : '[Umsatzsteuer-Identifikationsnummer gemäß § 27 a UStG, falls vorhanden – sonst Abschnitt löschen]';
        $lines[] = '';
        $lines[] = '## Verbraucherstreitbeilegung';
        $lines[] = '';
        $lines[] = 'Wir sind nicht bereit oder verpflichtet, an Streitbeilegungsverfahren vor einer Verbraucherschlichtungsstelle teilzunehmen.';

        return implode("\n", $lines) . "\n";
    }
}
