<?php

declare(strict_types=1);

namespace Nebrix\View;

use Nebrix\Core\Container;
use Nebrix\Game\GameImageStore;
use Nebrix\Marketing\ImageVariants;
use Nebrix\Marketing\MediaStore;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/**
 * Template helpers of the performance area:
 *
 * - picture('media'|'games', name, {alt, sizes, class, eager}): a
 *   <picture> with AVIF/WebP sources in several widths (srcset/sizes),
 *   the original as fallback, explicit width/height (no layout shift) and
 *   loading="lazy" decoding="async" unless the image is above the fold
 *   (eager: fetchpriority="high" for the LCP image).
 *
 * Services are resolved on first use, so pages without these helpers pay
 * nothing.
 */
final class PerformanceExtension extends AbstractExtension
{
    /** @var array<string, array{width: int, height: int, sources: array<string, list<array{width: int, file: string}>>}|null> manifests of this process */
    private array $manifests = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('picture', $this->picture(...), ['is_safe' => ['html']]),
            new TwigFunction('preload_fonts', $this->preloadFonts(...)),
            new TwigFunction('rum', $this->rum(...)),
        ];
    }

    /**
     * Attributes of the Web Vitals script for the page being rendered
     * (null = not measured), see RealUserMonitoring.
     *
     * @return array{page: string, rate: int}|null
     */
    public function rum(): ?array
    {
        return $this->container->get(\Nebrix\Performance\RealUserMonitoring::class)->forPage($this->container->get(View::class)->currentRequest());
    }

    /**
     * Versioned URLs of the critical self-hosted fonts to preload
     * (public/assets/fonts/critical/*.woff2). Nebrix ships no web fonts –
     * its font stacks use the fonts of the device – so this is empty unless
     * an installation adds some.
     *
     * @return list<string>
     */
    public function preloadFonts(): array
    {
        static $fonts = null;
        if ($fonts === null) {
            $fonts = [];
            $directory = $this->container->get(\Nebrix\Core\Config::class)->string('paths.public') . '/assets/fonts/critical';
            foreach (is_dir($directory) ? (glob($directory . '/*.woff2') ?: []) : [] as $file) {
                if (preg_match('/^[A-Za-z0-9._-]+\.woff2$/', basename($file)) === 1) {
                    $fonts[] = '/assets/fonts/critical/' . basename($file) . '?v=' . substr(md5((string) filemtime($file)), 0, 8);
                }
            }
        }

        return $fonts;
    }

    /**
     * @param array{alt?: string, sizes?: string, class?: string, eager?: bool} $options
     */
    public function picture(string $kind, ?string $name, array $options = []): Markup
    {
        if ($name === null || preg_match(MediaStore::NAME_PATTERN, $name) !== 1 || !in_array($kind, ['media', 'games'], true)) {
            return new Markup('', 'UTF-8');
        }
        $store = $kind === 'games' ? $this->container->get(GameImageStore::class) : $this->container->get(MediaStore::class);
        $prefix = $kind === 'games' ? '/media/games/' : '/media/';
        $image = $this->image($kind, $store, $name);
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $sizes = (string) ($options['sizes'] ?? '100vw');
        $eager = (bool) ($options['eager'] ?? false);

        $html = '<picture>';
        foreach (ImageVariants::MIME as $format => $mime) {
            $srcset = array_map(static fn (array $source): string => $prefix . 'v/' . $source['file'] . ' ' . $source['width'] . 'w', $image['sources'][$format] ?? []);
            if ($srcset !== []) {
                $html .= '<source type="' . $mime . '" srcset="' . $e(implode(', ', $srcset)) . '" sizes="' . $e($sizes) . '">';
            }
        }
        $html .= '<img src="' . $e($prefix . $name) . '" alt="' . $e((string) ($options['alt'] ?? '')) . '"';
        if ($image['width'] > 0) {
            $html .= ' width="' . $image['width'] . '" height="' . $image['height'] . '"';
        }
        if (($options['class'] ?? '') !== '') {
            $html .= ' class="' . $e((string) $options['class']) . '"';
        }
        $html .= $eager ? ' fetchpriority="high">' : ' loading="lazy" decoding="async">';

        return new Markup($html . '</picture>', 'UTF-8');
    }

    /**
     * Size and variants of an image (manifest; without one the size of the
     * original and no variants until the scheduler created them).
     *
     * @return array{width: int, height: int, sources: array<string, list<array{width: int, file: string}>>}
     */
    private function image(string $kind, MediaStore $store, string $name): array
    {
        $key = $kind . '/' . $name;
        if (!array_key_exists($key, $this->manifests)) {
            $manifest = $store->variants()->manifest($name);
            if ($manifest === null) {
                $file = $store->path($name);
                $info = $file !== null ? @getimagesize($file) : false;
                $manifest = ['width' => $info !== false ? $info[0] : 0, 'height' => $info !== false ? $info[1] : 0, 'sources' => []];
            }
            $this->manifests[$key] = ['width' => $manifest['width'], 'height' => $manifest['height'], 'sources' => $manifest['sources']];
        }

        return $this->manifests[$key] ?? ['width' => 0, 'height' => 0, 'sources' => []];
    }
}
