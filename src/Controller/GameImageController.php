<?php

declare(strict_types=1);

namespace Nebrix\Controller;

use Nebrix\Authorization\Permission;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;

/**
 * Cover images of games (/media/games/{name}): public while the image
 * belongs to an active game; images of inactive games only for staff with
 * products.view. Served like the marketing images – as attachment, with
 * nosniff and a sandbox policy – so an image can never run as a page.
 */
final class GameImageController extends Controller
{
    public function __construct(
        private readonly GameImageStore $images,
        private readonly GameRepository $games,
    ) {
    }

    public function show(Request $request, string $name): Response
    {
        $file = $this->images->path($name) ?? throw HttpException::notFound();
        $public = $this->games->isPublicImage($name);
        if (!$public && !($this->games->isImage($name) && $this->can($request, Permission::PRODUCTS_VIEW))) {
            throw HttpException::notFound();
        }

        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => GameImageStore::mime($name),
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // Public covers are also the preview image of the game page in social networks.
            'Cross-Origin-Resource-Policy' => $public ? 'cross-origin' : 'same-origin',
            'Cache-Control' => $public ? 'public, max-age=31536000, immutable' : 'private, no-store', // random name per upload: the content never changes
        ]);
    }
}
