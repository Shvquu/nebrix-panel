<?php

declare(strict_types=1);

namespace Nebrix\Catalog\Location;

/**
 * Countries a location (data centre) can be in: ISO 3166-1 alpha-2 code
 * => English name (translated like every other text, resources/lang/de/
 * catalog.php). The list covers the countries hosting providers usually
 * run data centres in; codes outside it are refused.
 */
final class Countries
{
    public const NAMES = [
        'AE' => 'United Arab Emirates', 'AT' => 'Austria', 'AU' => 'Australia', 'BE' => 'Belgium', 'BG' => 'Bulgaria',
        'BR' => 'Brazil', 'CA' => 'Canada', 'CH' => 'Switzerland', 'CL' => 'Chile', 'CY' => 'Cyprus', 'CZ' => 'Czechia',
        'DE' => 'Germany', 'DK' => 'Denmark', 'EE' => 'Estonia', 'ES' => 'Spain', 'FI' => 'Finland', 'FR' => 'France',
        'GB' => 'United Kingdom', 'GR' => 'Greece', 'HK' => 'Hong Kong', 'HR' => 'Croatia', 'HU' => 'Hungary', 'IE' => 'Ireland',
        'IL' => 'Israel', 'IN' => 'India', 'IS' => 'Iceland', 'IT' => 'Italy', 'JP' => 'Japan', 'KR' => 'South Korea',
        'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'LV' => 'Latvia', 'MD' => 'Moldova', 'MT' => 'Malta', 'MX' => 'Mexico',
        'NL' => 'Netherlands', 'NO' => 'Norway', 'NZ' => 'New Zealand', 'PL' => 'Poland', 'PT' => 'Portugal', 'RO' => 'Romania',
        'RS' => 'Serbia', 'SE' => 'Sweden', 'SG' => 'Singapore', 'SI' => 'Slovenia', 'SK' => 'Slovakia', 'TR' => 'Türkiye',
        'TW' => 'Taiwan', 'UA' => 'Ukraine', 'US' => 'United States', 'ZA' => 'South Africa',
    ];

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::NAMES);
    }

    /** English name (translate it for display); the code itself for unknown codes. */
    public static function name(string $code): string
    {
        return self::NAMES[$code] ?? $code;
    }

    /** The flag emoji of a country code (regional indicator symbols), '' for invalid codes. */
    public static function flag(string $code): string
    {
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            return '';
        }

        return mb_chr(0x1F1E6 + ord($code[0]) - 65, 'UTF-8') . mb_chr(0x1F1E6 + ord($code[1]) - 65, 'UTF-8');
    }

    /**
     * Options for a select, sorted by the name.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $names = self::NAMES;
        asort($names);

        return $names;
    }
}
