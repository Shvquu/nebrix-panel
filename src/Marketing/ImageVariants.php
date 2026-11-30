<?php

declare(strict_types=1);

namespace Nebrix\Marketing;

use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Responsive variants of the uploaded images of a MediaStore (marketing
 * images, game covers): 480, 960 and 1600 px wide (never wider than the
 * original) in AVIF and WebP – whatever the GD build of this server can
 * write (detected at runtime; without GD or without both formats only the
 * original is used).
 *
 * - Files live next to the originals in "variants/", named
 *   <original>.<width>.<content hash>.<format>: a new encoding gets a new
 *   name, so browsers and proxies may cache them forever (immutable).
 * - A manifest <original>.json records the size of the original and the
 *   variants; templates read it to build <picture>/srcset with explicit
 *   width and height (no layout shift).
 * - Generated when an image is uploaded and by the scheduler for images
 *   that have none yet (task media.variants), never while a page renders.
 */
final class ImageVariants
{
    /** Widths of the variants in pixels. */
    public const WIDTHS = [480, 960, 1600];

    /**
     * <original base name>.<width>.<hash>.<format> – the width as write()
     * prints it: 1 to 4 digits without leading zero. Images narrower than
     * 10 px get a variant in their own width too; a stricter pattern would
     * leave those files unlisted, unserved and undeletable. Keep in sync
     * with the routes in config/routes/performance.php.
     */
    public const NAME_PATTERN = '/^([a-f0-9]{32})\.([1-9]\d{0,3})\.([a-f0-9]{10})\.(avif|webp)$/';

    /** Formats in the order browsers should pick them (smallest first). */
    public const MIME = ['avif' => 'image/avif', 'webp' => 'image/webp'];

    private const MANIFEST_VERSION = 1;

    /** Quality per format (AVIF 0–100 with speed 8 of 0–10; WebP 0–100). */
    private const QUALITY = ['avif' => 52, 'webp' => 80];

    public function __construct(
        private readonly string $directory,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Formats this PHP build can write.
     *
     * @return list<string>
     */
    public static function formats(): array
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagetypes')) {
            return [];
        }
        $formats = [];
        if (function_exists('imageavif') && defined('IMG_AVIF') && (imagetypes() & IMG_AVIF) !== 0) {
            $formats[] = 'avif';
        }
        if (function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0) {
            $formats[] = 'webp';
        }

        return $formats;
    }

    /**
     * Widths of the variants of an image of the given width: the standard
     * widths below it and the width of the original (at most 1600 px).
     *
     * @return list<int>
     */
    public static function widthsFor(int $width): array
    {
        $widths = array_values(array_filter(self::WIDTHS, static fn (int $w): bool => $w < $width));
        $widths[] = min($width, max(self::WIDTHS));

        return array_values(array_unique($widths));
    }

    /**
     * The manifest of an original (null = none yet).
     *
     * @return array{width: int, height: int, formats: list<string>, sources: array<string, list<array{width: int, file: string}>>}|null
     */
    public function manifest(string $original): ?array
    {
        $base = self::base($original);
        if ($base === null) {
            return null;
        }
        $file = $this->directory . '/' . $base . '.json';
        $json = is_file($file) ? @file_get_contents($file) : false;
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || ($data['version'] ?? null) !== self::MANIFEST_VERSION || !is_int($data['width'] ?? null) || !is_int($data['height'] ?? null)) {
            return null;
        }
        $sources = [];
        foreach (self::MIME as $format => $mime) {
            foreach (is_array($data['sources'][$format] ?? null) ? $data['sources'][$format] : [] as $source) {
                if (is_array($source) && is_int($source['width'] ?? null) && is_string($source['file'] ?? null) && preg_match(self::NAME_PATTERN, $source['file']) === 1) {
                    $sources[$format][] = ['width' => $source['width'], 'file' => $source['file']];
                }
            }
        }

        return [
            'width' => $data['width'],
            'height' => $data['height'],
            'formats' => array_values(array_filter(is_array($data['formats'] ?? null) ? $data['formats'] : [], 'is_string')),
            'sources' => $sources,
        ];
    }

    /** Whether the original still needs (new) variants: no manifest, or this server can write more formats now. */
    public function outdated(string $original): bool
    {
        $manifest = $this->manifest($original);

        return $manifest === null || array_diff(self::formats(), $manifest['formats']) !== [];
    }

    /**
     * Creates the variants and the manifest of an original. Without GD
     * support the manifest records the size only (the original is used).
     *
     * @return array{width: int, height: int, formats: list<string>, sources: array<string, list<array{width: int, file: string}>>}
     *
     * @throws RuntimeException when the file is not a readable image or a variant cannot be written
     */
    public function generate(string $original, string $sourcePath): array
    {
        $base = self::base($original) ?? throw new RuntimeException('Invalid image name.');
        $info = @getimagesize($sourcePath);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new RuntimeException('The image cannot be read.');
        }
        [$width, $height] = [$info[0], $info[1]];
        $formats = self::formats();
        $sources = [];
        $previous = $this->manifest($original);
        if ($formats !== []) {
            $data = file_get_contents($sourcePath);
            $image = is_string($data) ? @imagecreatefromstring($data) : false;
            if ($image === false) {
                throw new RuntimeException('The image cannot be decoded.');
            }
            // Palette PNGs (e.g. optimised images): WebP and AVIF need a true-colour image.
            if (!imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            // GD images are freed when the objects go out of scope.
            foreach (self::widthsFor($width) as $targetWidth) {
                $resized = $this->resize($image, $width, $height, $targetWidth, max(1, (int) round($height * $targetWidth / $width)));
                foreach ($formats as $format) {
                    $sources[$format][] = ['width' => $targetWidth, 'file' => $this->write($base, $targetWidth, $format, $this->encode($resized, $format))];
                }
                unset($resized);
            }
            unset($image);
        }
        $manifest = ['version' => self::MANIFEST_VERSION, 'source' => $original, 'width' => $width, 'height' => $height, 'formats' => $formats, 'sources' => $sources];
        $this->atomicWrite($this->directory . '/' . $base . '.json', (string) json_encode($manifest, JSON_UNESCAPED_SLASHES));
        // Files of an earlier encoding that are no longer listed.
        $current = [];
        foreach ($sources as $list) {
            foreach ($list as $source) {
                $current[$source['file']] = true;
            }
        }
        foreach ($previous['sources'] ?? [] as $list) {
            foreach ($list as $source) {
                if (!isset($current[$source['file']])) {
                    @unlink($this->directory . '/' . $source['file']);
                }
            }
        }

        return ['width' => $width, 'height' => $height, 'formats' => $formats, 'sources' => $sources];
    }

    /** Absolute path of a variant file, or null for unknown or malformed names. */
    public function path(string $variant): ?string
    {
        if (preg_match(self::NAME_PATTERN, $variant) !== 1) {
            return null;
        }
        $file = $this->directory . '/' . $variant;

        return is_file($file) ? $file : null;
    }

    /** The original base name of a variant ("<32 hex>"), or null. */
    public static function originalBase(string $variant): ?string
    {
        return preg_match(self::NAME_PATTERN, $variant, $match) === 1 ? $match[1] : null;
    }

    /** Deletes the variants and the manifest of an original. */
    public function delete(string $original): void
    {
        $base = self::base($original);
        if ($base === null || !is_dir($this->directory)) {
            return;
        }
        foreach (glob($this->directory . '/' . $base . '.*') ?: [] as $file) {
            if (preg_match(self::NAME_PATTERN, basename($file)) === 1 || basename($file) === $base . '.json') {
                @unlink($file);
            }
        }
    }

    private static function base(string $original): ?string
    {
        return preg_match('/^([a-f0-9]{32})\.(png|jpg)$/', $original, $match) === 1 ? $match[1] : null;
    }

    private function resize(\GdImage $image, int $width, int $height, int $targetWidth, int $targetHeight): \GdImage
    {
        if ($targetWidth === $width) {
            return $image;
        }
        $resized = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($resized === false) {
            throw new RuntimeException('Out of memory while resizing the image.');
        }
        // Keep transparency of PNG images.
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagefill($resized, 0, 0, (int) imagecolorallocatealpha($resized, 0, 0, 0, 127));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $resized;
    }

    private function encode(\GdImage $image, string $format): string
    {
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = $format === 'avif' ? imageavif($image, null, self::QUALITY['avif'], 8) : imagewebp($image, null, self::QUALITY['webp']);
        } finally {
            $data = (string) ob_get_clean();
        }
        if (!$ok || $data === '') {
            throw new RuntimeException(sprintf('The %s variant could not be encoded.', $format));
        }

        return $data;
    }

    private function write(string $base, int $width, string $format, string $data): string
    {
        $name = sprintf('%s.%d.%s.%s', $base, $width, substr(hash('sha256', $data), 0, 10), $format);
        $this->atomicWrite($this->directory . '/' . $name, $data);

        return $name;
    }

    private function atomicWrite(string $file, string $data): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('The variants directory is not writable.');
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $data, LOCK_EX) !== strlen($data) || !@chmod($tmp, 0640) || !@rename($tmp, $file)) {
            @unlink($tmp);
            $this->logger?->error('Image variant could not be written', ['file' => basename($file)]);
            throw new RuntimeException('The image variant could not be saved.');
        }
    }
}
