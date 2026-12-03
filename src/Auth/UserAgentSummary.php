<?php

declare(strict_types=1);

namespace Nebrix\Auth;

/**
 * Turns a raw User-Agent string into a short device summary for the security
 * page ("Chrome on Windows", "Safari on iPhone"). Only a handful of well-known
 * tokens are recognised; unknown strings yield null parts, so the template
 * falls back to a generic label and keeps the raw string in a title attribute.
 * No lookups, no external data.
 */
final class UserAgentSummary
{
    public const KIND_DESKTOP = 'desktop';
    public const KIND_MOBILE = 'mobile';
    public const KIND_TABLET = 'tablet';
    public const KIND_BOT = 'bot';
    public const KIND_UNKNOWN = 'unknown';

    /** Browser tokens in the order they must be checked (Chromium derivatives before Chrome, Chrome before Safari). */
    private const BROWSERS = [
        'EdgiOS/' => 'Edge', 'EdgA/' => 'Edge', 'Edg/' => 'Edge', 'Edge/' => 'Edge',
        'OPR/' => 'Opera', 'Opera' => 'Opera', 'SamsungBrowser/' => 'Samsung Internet', 'Vivaldi/' => 'Vivaldi', 'Brave/' => 'Brave',
        'FxiOS/' => 'Firefox', 'Firefox/' => 'Firefox', 'CriOS/' => 'Chrome', 'HeadlessChrome/' => 'Chrome', 'Chromium/' => 'Chromium', 'Chrome/' => 'Chrome',
        'Trident/' => 'Internet Explorer', 'MSIE ' => 'Internet Explorer',
    ];

    private const BOT_TOKENS = ['bot', 'crawler', 'spider', 'slurp', 'curl/', 'wget/', 'python-requests', 'python-urllib', 'go-http-client', 'okhttp', 'java/', 'libwww', 'httpclient', 'nebrixtest', 'phpunit', 'postman', 'insomnia'];

    /**
     * @return array{browser: string|null, os: string|null, kind: string}
     */
    public static function describe(?string $userAgent): array
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return ['browser' => null, 'os' => null, 'kind' => self::KIND_UNKNOWN];
        }
        $lower = strtolower($ua);
        foreach (self::BOT_TOKENS as $token) {
            if (str_contains($lower, $token)) {
                return ['browser' => null, 'os' => null, 'kind' => self::KIND_BOT];
            }
        }

        $browser = null;
        foreach (self::BROWSERS as $token => $name) {
            if (str_contains($ua, $token)) {
                $browser = $name;
                break;
            }
        }
        if ($browser === null && str_contains($ua, 'Safari/') && (str_contains($ua, 'Version/') || str_contains($ua, 'Mobile/'))) {
            $browser = 'Safari';
        }

        [$os, $kind] = self::platform($ua);
        if ($kind === self::KIND_UNKNOWN && $browser !== null) {
            $kind = self::KIND_DESKTOP;
        }

        return ['browser' => $browser, 'os' => $os, 'kind' => $kind];
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private static function platform(string $ua): array
    {
        if (str_contains($ua, 'Windows Phone')) {
            return ['Windows Phone', self::KIND_MOBILE];
        }
        if (str_contains($ua, 'Windows')) {
            return ['Windows', self::KIND_DESKTOP];
        }
        if (str_contains($ua, 'iPhone') || str_contains($ua, 'iPod')) {
            return ['iPhone', self::KIND_MOBILE];
        }
        if (str_contains($ua, 'iPad')) {
            return ['iPad', self::KIND_TABLET];
        }
        if (str_contains($ua, 'Android')) {
            return ['Android', str_contains($ua, 'Mobile') ? self::KIND_MOBILE : self::KIND_TABLET];
        }
        if (str_contains($ua, 'CrOS')) {
            return ['ChromeOS', self::KIND_DESKTOP];
        }
        if (str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh')) {
            return ['macOS', self::KIND_DESKTOP];
        }
        if (str_contains($ua, 'FreeBSD') || str_contains($ua, 'OpenBSD') || str_contains($ua, 'NetBSD')) {
            return ['BSD', self::KIND_DESKTOP];
        }
        if (str_contains($ua, 'Linux') || str_contains($ua, 'X11')) {
            return ['Linux', self::KIND_DESKTOP];
        }

        return [null, self::KIND_UNKNOWN];
    }
}
