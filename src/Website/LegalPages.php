<?php

declare(strict_types=1);

namespace Nebrix\Website;

use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;

/**
 * Imprint, privacy policy, terms and conditions, the payment information
 * page and the cancellation policy (Widerrufsbelehrung) as pages of the panel
 * (/impressum, /datenschutz, /agb, /zahlungsarten, /widerruf;
 * DOCUMENTATION/CONFIGURATION.md). The texts are written in Markdown under
 * Admin → Configuration → Legal texts.
 *
 * A page exists while its text is not empty. Its address then replaces the
 * external address of Settings → General (general.imprint_url …) wherever
 * the panel links to it; without a text the external address is used. The
 * payment information page and the cancellation policy have no external
 * address.
 */
final class LegalPages
{
    /** kind => [path, setting of the text, setting of the external address or null, title] */
    public const PAGES = [
        'imprint' => ['/impressum', 'legal.imprint_text', 'general.imprint_url', 'Imprint'],
        'privacy' => ['/datenschutz', 'legal.privacy_text', 'general.privacy_url', 'Privacy policy'],
        'terms' => ['/agb', 'legal.terms_text', 'general.terms_url', 'Terms and conditions'],
        'payment' => ['/zahlungsarten', 'legal.payment_text', null, 'Payment methods'],
        'withdrawal' => ['/widerruf', 'legal.withdrawal_text', null, 'Cancellation policy'],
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
        if ($this->exists($kind)) {
            return self::path($kind);
        }

        return $this->externalUrl($kind);
    }

    /** The external address of Settings → General, '' if the page has none. */
    public function externalUrl(string $kind): string
    {
        $key = self::PAGES[$kind][2];

        return $key === null ? '' : $this->settings->string($key);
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

    /**
     * A first draft of the payment information page (/zahlungsarten) from
     * the enabled payment methods, offered while no text is saved. Payment
     * providers such as Klarna ask for the address of such a page. The Klarna
     * part covers invoice, three instalments and financing (Klarna through
     * Stripe Checkout); options that are not offered must be removed.
     */
    public function paymentDraft(): string
    {
        $stripe = $this->settings->bool('payments.stripe.enabled');
        $lines = [
            'Sie bezahlen Bestellungen, Verlängerungen und Rechnungen online in Ihrem Kundenkonto. Die Zahlung ist mit Abschluss der Bestellung bzw. bei Erhalt der Rechnung fällig. Folgende Zahlungsarten bieten wir an:',
            '',
        ];
        if ($stripe) {
            $lines[] = '## Kreditkarte';
            $lines[] = '';
            $lines[] = 'Sie bezahlen mit Ihrer Kreditkarte (z. B. Visa, Mastercard oder American Express). Die Zahlung wird über den Zahlungsdienstleister Stripe abgewickelt. Ihre Karte wird belastet, sobald Sie die Zahlung abschließen.';
            $lines[] = '';
            if ($this->settings->bool('payments.stripe.sepa_debit')) {
                $lines[] = '## SEPA-Lastschrift';
                $lines[] = '';
                $lines[] = 'Sie erteilen uns über Stripe ein SEPA-Lastschriftmandat. Den Betrag ziehen wir frühestens nach Ablauf der angekündigten Frist von Ihrem Konto ein; über den Termin informieren wir Sie vorab per E-Mail.';
                $lines[] = '';
            }
        }
        if ($this->settings->bool('payments.paypal.enabled')) {
            $lines[] = '## PayPal';
            $lines[] = '';
            $lines[] = 'Sie werden zur Website von PayPal weitergeleitet und bezahlen dort mit Ihrem PayPal-Konto oder den von PayPal angebotenen Zahlungsmitteln. Die Belastung erfolgt mit Abschluss der Zahlung bei PayPal.';
            $lines[] = '';
        }
        if ($this->settings->bool('payments.credit.enabled')) {
            $lines[] = '## Guthaben';
            $lines[] = '';
            $lines[] = 'Sie können Rechnungen mit dem Guthaben Ihres Kundenkontos bezahlen. Der Betrag wird mit Abschluss der Zahlung von Ihrem Guthaben abgezogen.';
            $lines[] = '';
        }
        $lines[] = '## Klarna';
        $lines[] = '';
        $lines[] = 'In Zusammenarbeit mit [Klarna](https://www.klarna.com/de/) (Klarna Bank AB (publ), Sveavägen 46, 111 34 Stockholm, Schweden)' . ($stripe ? ' und über den Zahlungsdienstleister Stripe' : '') . ' bieten wir Ihnen die folgenden Zahlungsoptionen an. Die Zahlung erfolgt jeweils an Klarna. Ob Ihnen eine Klarna-Zahlungsart zur Verfügung steht, entscheidet Klarna nach einer Prüfung; welche Optionen und Bedingungen für Sie gelten, sehen Sie im Bestellvorgang.';
        $lines[] = '';
        $lines[] = '### Rechnung';
        $lines[] = '';
        $lines[] = 'Sie bezahlen erst nach dem Kauf. Die Zahlungsfrist beträgt 30 Tage. Wann die Frist beginnt und wie Sie bezahlen, teilt Klarna Ihnen mit.';
        $lines[] = '';
        $lines[] = '### In 3 Teilbeträgen bezahlen';
        $lines[] = '';
        $lines[] = 'Sie bezahlen den Kaufpreis in drei Teilbeträgen. Höhe und Fälligkeit der Teilbeträge werden Ihnen im Bestellvorgang angezeigt.';
        $lines[] = '';
        $lines[] = '### Ratenkauf (Finanzierung)';
        $lines[] = '';
        $lines[] = 'Sie bezahlen den Kaufpreis in monatlichen Raten. Laufzeit, Höhe der Raten und gegebenenfalls anfallende Zinsen und Kosten werden Ihnen im Bestellvorgang angezeigt.';
        $lines[] = '';
        $lines[] = '**Achtung! Kreditaufnahme kostet Geld.**';
        $lines[] = '';
        $lines[] = 'Weitere Informationen zu den Zahlungsarten von Klarna und zu deren Nutzungsbedingungen finden Sie auf [klarna.com](https://www.klarna.com/de/).';

        return implode("\n", $lines) . "\n";
    }
}
