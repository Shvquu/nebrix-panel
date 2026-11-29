<?php

declare(strict_types=1);

namespace Nebrix\Performance;

use Nebrix\Auth\User;
use Nebrix\Controller\WebsiteController;
use Nebrix\Http\Request;
use Nebrix\Http\Route;
use Nebrix\Http\Router;
use Nebrix\Settings\SettingsRepository;

/**
 * Which pages measure Web Vitals (rum.js) and which beacons are accepted:
 *
 * - pages of signed-in users in the customer area and the administration:
 *   performance.rum_enabled (default on),
 * - the public website and every page of visitors who are not signed in:
 *   performance.rum_website (default off),
 * - a share of performance.rum_sample_percent of the page views (default
 *   10 %), decided in the browser,
 * - only page types (route patterns) of real GET routes – a beacon cannot
 *   invent page names – and page types of the administration (/admin…)
 *   only from staff sessions.
 */
class RealUserMonitoring
{
    /** User agents of bots, crawlers, monitoring and headless browsers – their measurements are ignored. */
    private const BOTS = '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl|wget|python|go-http|java\/|httpclient|okhttp|phantom|selenium|playwright|puppeteer/i';

    /** @var array<string, Route>|null page type => route of every GET route */
    private ?array $pages = null;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Router $router,
    ) {
    }

    public static function isBot(string $userAgent): bool
    {
        return $userAgent === '' || preg_match(self::BOTS, $userAgent) === 1;
    }

    /** Pages of the public website (website layout) – measured only with performance.rum_website. */
    public static function isWebsite(Route $route): bool
    {
        $class = $route->handler[0];

        return $class === WebsiteController::class || str_starts_with($class, 'Nebrix\\Controller\\Marketing\\');
    }

    /**
     * Attributes of the measurement script for the page being rendered,
     * or null when it is not measured.
     *
     * @return array{page: string, rate: int}|null
     */
    public function forPage(?Request $request): ?array
    {
        $route = $request?->attribute('_route');
        if (!$route instanceof Route || $request === null || $request->method() !== 'GET' || !$this->measures($route, $request->attribute('user') !== null)) {
            return null;
        }

        return ['page' => WebVitals::pageType($route), 'rate' => $this->sampleRate()];
    }

    /** Pages of the administration. */
    public static function isAdmin(Route $route): bool
    {
        return $route->path === '/admin' || str_starts_with($route->path, '/admin/');
    }

    /**
     * The route of a page type sent by a beacon, when it is measured;
     * otherwise null. Only staff report pages of the administration.
     *
     * @param User|null $user the signed-in user of the beacon's session
     */
    public function acceptedPage(string $page, ?User $user): ?Route
    {
        if ($this->pages === null) {
            $this->pages = [];
            foreach ($this->router->routes() as $route) {
                if (in_array('GET', $route->methods, true) && !$route->stateless) {
                    $this->pages[WebVitals::pageType($route)] ??= $route;
                }
            }
        }
        $route = $this->pages[$page] ?? null;
        if ($route === null || (self::isAdmin($route) && !($user?->isStaff() ?? false))) {
            return null;
        }

        return $this->measures($route, $user !== null) ? $route : null;
    }

    public function sampleRate(): int
    {
        return max(1, min(100, $this->settings->int('performance.rum_sample_percent')));
    }

    private function measures(Route $route, bool $signedIn): bool
    {
        return $signedIn && !self::isWebsite($route)
            ? $this->settings->bool('performance.rum_enabled')
            : $this->settings->bool('performance.rum_website');
    }
}
