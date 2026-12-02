<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\View;

use PHPUnit\Framework\TestCase;

/**
 * Both themes of public/assets/css/ui.css meet WCAG AA: text tokens reach
 * 4.5:1 on the surfaces they are used on, interface colours (focus ring,
 * accent) 3:1. The test parses the :root blocks of the stylesheet, resolves
 * var() chains, color-mix(in srgb, …) and rgba() tints over their surface
 * with plain arithmetic – no dependency. Values are the shipped defaults
 * (/branding.css may override the brand colours).
 */
final class ThemeContrastTest extends TestCase
{
    private const CSS = __DIR__ . '/../../../public/assets/css/ui.css';

    /** @var array<string, array<string, string>> theme => token => raw value */
    private array $themes = [];

    protected function setUp(): void
    {
        $css = (string) file_get_contents(self::CSS);
        $light = $this->block($css, ':root {');
        self::assertNotSame([], $light, 'ui.css declares the light tokens on :root');
        $dark = $this->block($css, ':root[data-theme="dark"] {');
        self::assertNotSame([], $dark, 'ui.css declares the dark tokens on :root[data-theme="dark"]');
        $this->themes = ['light' => $light, 'dark' => $dark + $light];

        // The media-query block for devices in dark mode must set the same tokens as the attribute block.
        $media = $this->block($css, ':root:not([data-theme="light"]) {');
        self::assertSame($dark, $media, 'Both dark blocks alias the same --ui-dark-* constants.');
    }

    /** @return iterable<string, array{string, string, string, float}> theme, foreground, background (over --ui-card when translucent), minimum */
    public static function pairs(): iterable
    {
        $text = [
            ['--ui-text', '--ui-card'], ['--ui-text', '--ui-bg'], ['--ui-text', '--ui-bg-2'], ['--ui-text', '--ui-elevated'],
            ['--ui-text-2', '--ui-card'], ['--ui-text-2', '--ui-bg'],
            ['--ui-text-muted', '--ui-card'], ['--ui-text-muted', '--ui-bg'], ['--ui-text-muted', '--ui-bg-2'],
            ['--ui-link', '--ui-card'], ['--ui-link', '--ui-bg'], ['--ui-link', '--ui-accent-bg'],
            ['--ui-success', '--ui-success-bg'], ['--ui-warning', '--ui-warning-bg'], ['--ui-danger', '--ui-danger-bg'], ['--ui-info', '--ui-info-bg'],
            ['--ui-success', '--ui-card'], ['--ui-warning', '--ui-card'], ['--ui-danger', '--ui-card'], ['--ui-info', '--ui-card'],
            ['--ui-text-2', '--ui-neutral-bg'], ['--ui-text', '--ui-neutral-bg'],
            ['--ui-on-accent', '--ui-accent'], ['#ffffff', '--ui-danger-solid'], ['#ffffff', '--ui-success-solid'], ['#ffffff', '--ui-warning-solid'],
            ['--ui-sidebar-text', '--ui-sidebar-bg'], ['--ui-sidebar-muted', '--ui-sidebar-bg'], ['--ui-sidebar-active-text', '--ui-sidebar-bg'],
            ['--ui-sidebar-text', '--ui-sidebar-hover'], ['--ui-sidebar-muted', '--ui-sidebar-hover'],
            ['--ui-bg', '--ui-text'], // tooltip: page colour on text colour
        ];
        $ui = [['--ui-focus', '--ui-card'], ['--ui-focus', '--ui-bg'], ['--ui-accent', '--ui-card'], ['--ui-accent', '--ui-bg'], ['--ui-focus', '--ui-sidebar-bg']];
        foreach (['light', 'dark'] as $theme) {
            foreach ($text as [$fg, $bg]) {
                yield "$theme $fg on $bg" => [$theme, $fg, $bg, 4.5];
            }
            foreach ($ui as [$fg, $bg]) {
                yield "$theme $fg on $bg (ui)" => [$theme, $fg, $bg, 3.0];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pairs')]
    public function testTokenPairsMeetTheMinimumContrast(string $theme, string $foreground, string $background, float $minimum): void
    {
        $card = $this->rgb($this->resolve($theme, '--ui-card'));
        $bg = $this->composite($this->resolve($theme, $background), $card);
        $fg = $this->composite($this->resolve($theme, $foreground), $bg);
        $ratio = $this->contrast($fg, $bg);
        self::assertGreaterThanOrEqual($minimum, round($ratio, 2), sprintf('%s: %s (%s) on %s (%s) is %.2f:1', $theme, $foreground, self::hex($fg), $background, self::hex($bg), $ratio));
    }

    public function testDarkIsThePrimaryPaletteOfTheBrief(): void
    {
        $dark = $this->themes['dark'];
        self::assertSame('#080b16', $this->resolve('dark', '--ui-bg'));
        self::assertSame('#0d1221', $this->resolve('dark', '--ui-bg-2'));
        self::assertSame('#121a2b', $this->resolve('dark', '--ui-card'));
        self::assertSame('#172238', $this->resolve('dark', '--ui-elevated'));
        self::assertSame('#25334d', $this->resolve('dark', '--ui-border'));
        self::assertSame('#7545f5', $this->resolve('dark', '--ui-accent'));
        self::assertSame('#465bff', $this->resolve('dark', '--ui-accent-2'));
        self::assertSame('#20c8e8', $this->resolve('dark', '--ui-highlight'));
        self::assertSame('dark', $dark['color-scheme']);
        self::assertSame('light', $this->themes['light']['color-scheme']);
    }

    /**
     * Declarations of the first block that starts with $selector.
     *
     * @return array<string, string>
     */
    private function block(string $css, string $selector): array
    {
        $start = strpos($css, $selector);
        if ($start === false) {
            return [];
        }
        $start += strlen($selector);
        $end = strpos($css, '}', $start);
        $declarations = [];
        foreach (explode(';', substr($css, $start, (int) $end - $start)) as $declaration) {
            $declaration = preg_replace('#/\*.*?\*/#s', '', $declaration);
            if (!str_contains((string) $declaration, ':')) {
                continue;
            }
            [$name, $value] = explode(':', (string) $declaration, 2);
            $declarations[trim($name)] = trim($value);
        }

        return $declarations;
    }

    /** Resolves a token (or literal) of a theme to a colour string: #rrggbb or rgba(r, g, b, a). */
    private function resolve(string $theme, string $value, int $depth = 0): string
    {
        self::assertLessThan(12, $depth, 'var() chain too deep: ' . $value);
        $value = trim($value);
        if (str_starts_with($value, '--')) {
            self::assertArrayHasKey($value, $this->themes[$theme], "$theme theme defines $value");

            return $this->resolve($theme, $this->themes[$theme][$value], $depth + 1);
        }
        if (preg_match('/^var\((--[a-z0-9-]+)\)$/', $value, $m) === 1) {
            return $this->resolve($theme, $m[1], $depth + 1);
        }
        if (preg_match('/^color-mix\(in srgb,\s*(.+?)\s+(\d+)%,\s*(.+)\)$/', $value, $m) === 1) {
            $a = $this->rgb($this->resolve($theme, $m[1], $depth + 1));
            $b = $this->rgb($this->resolve($theme, $m[3], $depth + 1));
            if ($m[3] === 'transparent') {
                return sprintf('rgba(%d, %d, %d, %s)', $a[0], $a[1], $a[2], (int) $m[2] / 100);
            }
            $p = (int) $m[2] / 100;

            return self::hex([$a[0] * $p + $b[0] * (1 - $p), $a[1] * $p + $b[1] * (1 - $p), $a[2] * $p + $b[2] * (1 - $p)]);
        }
        if ($value === 'transparent') {
            return 'rgba(0, 0, 0, 0)';
        }
        self::assertMatchesRegularExpression('/^(#[0-9a-f]{6}|rgba\()/i', $value, 'colour token: ' . $value);

        return strtolower($value);
    }

    /** @return array{float, float, float} */
    private function rgb(string $colour): array
    {
        if (preg_match('/^rgba\((\d+),\s*(\d+),\s*(\d+)/', $colour, $m) === 1) {
            return [(float) $m[1], (float) $m[2], (float) $m[3]];
        }

        return [(float) hexdec(substr($colour, 1, 2)), (float) hexdec(substr($colour, 3, 2)), (float) hexdec(substr($colour, 5, 2))];
    }

    /**
     * A translucent colour flattened over a surface.
     *
     * @param array{float, float, float} $over
     * @return array{float, float, float}
     */
    private function composite(string $colour, array $over): array
    {
        $rgb = $this->rgb($colour);
        $alpha = preg_match('/^rgba\(\d+,\s*\d+,\s*\d+,\s*([0-9.]+)\)/', $colour, $m) === 1 ? (float) $m[1] : 1.0;

        return [$rgb[0] * $alpha + $over[0] * (1 - $alpha), $rgb[1] * $alpha + $over[1] * (1 - $alpha), $rgb[2] * $alpha + $over[2] * (1 - $alpha)];
    }

    /** @param array{float, float, float} $rgb */
    private static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', (int) round($rgb[0]), (int) round($rgb[1]), (int) round($rgb[2]));
    }

    /**
     * @param array{float, float, float} $a
     * @param array{float, float, float} $b
     */
    private function contrast(array $a, array $b): float
    {
        $l1 = $this->luminance($a);
        $l2 = $this->luminance($b);

        return (max($l1, $l2) + .05) / (min($l1, $l2) + .05);
    }

    /** @param array{float, float, float} $rgb */
    private function luminance(array $rgb): float
    {
        $channel = static function (float $value): float {
            $value /= 255;

            return $value <= .03928 ? $value / 12.92 : (($value + .055) / 1.055) ** 2.4;
        };

        return .2126 * $channel($rgb[0]) + .7152 * $channel($rgb[1]) + .0722 * $channel($rgb[2]);
    }
}
