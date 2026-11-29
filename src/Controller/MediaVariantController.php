<?php

declare(strict_types=1);

namespace Nebrix\Controller;

use Nebrix\Authorization\Permission;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpCache;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Marketing\BlogPosts;
use Nebrix\Marketing\ImageVariants;
use Nebrix\Marketing\MediaStore;
use Nebrix\Settings\SettingsRepository;

/**
 * Responsive variants (AVIF/WebP) of the uploaded images: /media/v/{name}
 * for the marketing images, /media/games/v/{name} for game covers.
 *
 * The same rules as the originals (SeoController::media,
 * GameImageController): public while the original is (preview image,
 * cover of a public blog post, image of an active game), otherwise only
 * for staff with content.view / products.view. Served as attachment with
 * nosniff and a sandbox policy. Names carry a hash of the content, so
 * public variants are cached for a year as immutable.
 */
final class MediaVariantController extends Controller
{
    public function __construct(
        private readonly MediaStore $media,
        private readonly GameImageStore $gameImages,
        private readonly BlogPosts $posts,
        private readonly GameRepository $games,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function marketing(Request $request, string $name): Response
    {
        $original = self::original($this->media, $name) ?? throw HttpException::notFound();
        $public = $this->settings->string('seo.og_image') === $original || $this->posts->isPublicCover($original);
        if (!$public && !($this->posts->isCover($original) && $this->can($request, Permission::CONTENT_VIEW))) {
            throw HttpException::notFound();
        }

        return $this->serve($request, $this->media, $name, $public);
    }

    public function game(Request $request, string $name): Response
    {
        $original = self::original($this->gameImages, $name) ?? throw HttpException::notFound();
        $public = $this->games->isPublicImage($original);
        if (!$public && !($this->games->isImage($original) && $this->can($request, Permission::PRODUCTS_VIEW))) {
            throw HttpException::notFound();
        }

        return $this->serve($request, $this->gameImages, $name, $public);
    }

    /** The stored original of a variant name ("<base>.png" or "<base>.jpg"), or null. */
    private static function original(MediaStore $store, string $variant): ?string
    {
        $base = ImageVariants::originalBase($variant);
        foreach ($base !== null ? ['png', 'jpg'] : [] as $extension) {
            if ($store->path($base . '.' . $extension) !== null) {
                return $base . '.' . $extension;
            }
        }

        return null;
    }

    private function serve(Request $request, MediaStore $store, string $name, bool $public): Response
    {
        $file = $store->variants()->path($name) ?? throw HttpException::notFound();
        $format = (string) pathinfo($name, PATHINFO_EXTENSION);
        $response = new Response((string) file_get_contents($file), 200, [
            'Content-Type' => ImageVariants::MIME[$format] ?? 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => $public ? 'cross-origin' : 'same-origin',
            'Cache-Control' => $public ? 'public, max-age=31536000, immutable' : 'private, no-store',
        ]);

        return $public ? HttpCache::conditional($request, $response, '"' . substr($name, 0, -strlen($format) - 1) . '"') : $response;
    }
}
