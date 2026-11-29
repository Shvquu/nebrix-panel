<?php

declare(strict_types=1);

namespace Nebrix\Http;

use Nebrix\Controller\BrandingController;
use Nebrix\Controller\GameImageController;
use Nebrix\Controller\MediaVariantController;
use Nebrix\Controller\Marketing\BlogController;
use Nebrix\Controller\Marketing\LandingPageController;
use Nebrix\Controller\Marketing\SeoController;
use Nebrix\Controller\StatusController;
use Nebrix\Controller\WebsiteController;

/**
 * Conditional GET (ETag → 304 Not Modified) for an explicit list of public
 * responses, applied by the kernel after the controller:
 *
 * - **Public website pages** (start page, products, game pages, about,
 *   landing pages, blog, status page) for **guests only**: a request
 *   without a signed-in user whose response sets no cookie gets
 *   "Cache-Control: private, no-cache" and an ETag of the page, so the
 *   browser revalidates and receives an empty 304 when nothing changed.
 *   Signed-in users keep "no-store, private" – their pages are never
 *   stored.
 * - **Public resources** that set their own public Cache-Control (sitemap,
 *   robots.txt, blog feed, public images, brand stylesheet, status JSON):
 *   an ETag of the body and 304.
 *
 * Every other response is left alone (default: no-store).
 */
final class PublicCache
{
    /** @var array<class-string, list<string>> */
    private const GUEST_PAGES = [
        WebsiteController::class => ['home', 'products', 'show', 'game', 'about'],
        LandingPageController::class => ['show'],
        BlogController::class => ['index', 'show'],
        StatusController::class => ['show'],
    ];

    /** @var array<class-string, list<string>> */
    private const PUBLIC_RESOURCES = [
        SeoController::class => ['sitemap', 'robots', 'media'],
        BlogController::class => ['feed'],
        GameImageController::class => ['show'],
        MediaVariantController::class => ['marketing', 'game'],
        BrandingController::class => ['stylesheet'],
        StatusController::class => ['json'],
    ];

    public static function apply(Request $request, Response $response): Response
    {
        $route = $request->attribute('_route');
        if (!$route instanceof Route || !in_array($request->method(), ['GET', 'HEAD'], true) || $response->status() !== 200 || $response->hasHeader('ETag')) {
            return $response;
        }
        [$class, $method] = $route->handler;
        $cacheControl = strtolower((string) $response->header('Cache-Control'));
        if (in_array($method, self::PUBLIC_RESOURCES[$class] ?? [], true)) {
            return str_starts_with($cacheControl, 'public') ? HttpCache::conditional($request, $response, HttpCache::etag($response->body())) : $response;
        }
        if (in_array($method, self::GUEST_PAGES[$class] ?? [], true) && self::isGuest($request) && $response->cookies() === []
            && ($cacheControl === '' || $cacheControl === 'no-cache')) {
            $response->setHeader('Cache-Control', 'private, no-cache');
            $response->setHeader('Vary', 'Cookie');

            return HttpCache::conditional($request, $response, HttpCache::etag($response->body()));
        }

        return $response;
    }

    private static function isGuest(Request $request): bool
    {
        return $request->attribute('user') === null;
    }
}
