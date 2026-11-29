<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Account\TeamService;
use Nebrix\Dashboard\Sparklines;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Security\RateLimiter;
use Psr\Log\LoggerInterface;

/**
 * Data of the service cards that is loaded per card: mini graphs.
 * Own services and services shared with the "view" permission (team
 * access), like the resource graphs.
 */
final class ServiceCardController extends Controller
{
    private const SPARKLINES_PER_WINDOW = 240;
    private const WINDOW_SECONDS = 300;

    public function __construct(
        private readonly TeamService $team,
        private readonly Sparklines $sparklines,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function sparkline(Request $request, int $id): Response
    {
        $user = $this->user($request);
        $service = $this->team->service($id, $user, 'services.view');
        if ($service === null || !$this->sparklines->available($service)) {
            return Response::json(['error' => 'not_found'], 404);
        }
        if (!$this->limiter->attempt('dash-sparkline:' . $user->id, self::SPARKLINES_PER_WINDOW, self::WINDOW_SECONDS)) {
            return Response::json(['error' => 'too_many_requests'], 429);
        }
        try {
            return Response::json($this->sparklines->summary($service));
        } catch (IntegrationException $exception) {
            $this->logger->notice('Mini graph data unavailable', ['service' => $id, 'message' => $exception->getMessage()]);

            return Response::json(['error' => 'unavailable'], 502);
        }
    }
}
