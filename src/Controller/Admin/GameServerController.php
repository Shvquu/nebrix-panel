<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Http\SecurityHeaders;
use Nebrix\Integration\IntegrationException;
use Nebrix\Live\GameConsole;
use Nebrix\Security\RateLimiter;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;

/**
 * Game server console for staff (route permission services.manage, as the
 * VNC console): log, commands and power signals. The sessions are staff
 * sessions: the console proxy re-checks services.manage while they run.
 */
final class GameServerController extends Controller
{
    public function __construct(
        private readonly ServiceRepository $services,
        private readonly GameConsole $console,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function console(Request $request, int $id): Response
    {
        $service = $this->consoleService($id) ?? throw HttpException::notFound();
        $response = $this->render($request, 'admin/services/game_console.twig', ['service' => $service]);
        $response->setHeader('Content-Security-Policy', SecurityHeaders::contentSecurityPolicy(['connect-src' => [$this->console->proxyOrigin()]]));

        return $response;
    }

    public function consoleSession(Request $request, int $id): Response
    {
        $service = $this->consoleService($id);
        if ($service === null) {
            return Response::json(['error' => 'not_available'], 404);
        }
        if (!$this->limiter->attempt('game-console:' . $this->user($request)->id, 20, 300)) {
            return Response::json(['error' => 'too_many_requests'], 429);
        }
        try {
            $session = $this->console->open($service, $this->user($request), $request->clientIp(), true, staff: true);
        } catch (IntegrationException $exception) {
            return Response::json(['error' => mb_substr($exception->getMessage(), 0, 200)], 502);
        }
        $this->audit($request, 'service.game_console_opened_by_staff', 'service', $id);

        return Response::json(['url' => $session['url']]);
    }

    private function consoleService(int $id): ?Service
    {
        $service = $this->services->find($id);

        return $service !== null && $this->console->supports($service) ? $service : null;
    }
}
