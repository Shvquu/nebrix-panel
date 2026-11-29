<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Http\SecurityHeaders;
use Nebrix\Integration\IntegrationException;
use Nebrix\Live\GameConsole;
use Nebrix\Live\GameServerPanel;
use Nebrix\Live\ServiceAccess;
use Nebrix\Security\RateLimiter;
use Nebrix\Service\Service;
use Psr\Log\LoggerInterface;

/**
 * Game server comfort for customers: the live console (log for everyone
 * with "services.view", commands and power signals with the manage
 * permission) and the status query of the "Play now" section. Every
 * lookup is scoped to own and shared services.
 */
final class GameServerController extends Controller
{
    public function __construct(
        private readonly ServiceAccess $access,
        private readonly GameConsole $console,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
        private readonly GameServerPanel $panel,
    ) {
    }

    /**
     * Players and version of the game server (JSON for the "Play now"
     * section; server-side query of the service's own allocation, cached).
     */
    public function playStatus(Request $request, int $id): Response
    {
        $user = $this->user($request);
        $service = $this->access->find($user, $id) ?? throw HttpException::notFound();
        if (!$this->limiter->attempt('play-status:' . $user->id, 60, 60)) {
            return Response::json(['error' => 'too_many_requests'], 429);
        }
        $status = $service->category === 'minecraft' ? $this->panel->status($service) : null;
        if ($status === null) {
            return Response::json(['error' => 'not_available'], 404);
        }

        return Response::json($status);
    }

    public function console(Request $request, int $id): Response
    {
        $user = $this->user($request);
        $service = $this->consoleService($request, $id) ?? throw HttpException::notFound();

        $response = $this->render($request, 'customer/services/game_console.twig', [
            'service' => $service,
            'can_command' => $this->access->mayManage($user, $service),
        ]);
        $response->setHeader('Content-Security-Policy', SecurityHeaders::contentSecurityPolicy(['connect-src' => [$this->console->proxyOrigin()]]));

        return $response;
    }

    /** Issues a single-use console session (JSON for the console page). */
    public function consoleSession(Request $request, int $id): Response
    {
        $user = $this->user($request);
        $service = $this->consoleService($request, $id);
        if ($service === null) {
            return Response::json(['error' => 'not_available'], 404);
        }
        if (!$this->limiter->attempt('game-console:' . $user->id, 10, 300)) {
            return Response::json(['error' => 'too_many_requests'], 429);
        }
        $canCommand = $this->access->mayManage($user, $service);
        try {
            $session = $this->console->open($service, $user, $request->clientIp(), $canCommand);
        } catch (IntegrationException $exception) {
            $this->logger->warning('Game console could not be opened', ['service' => $id, 'message' => $exception->getMessage()]);

            return Response::json(['error' => 'unavailable'], 502);
        }
        $this->audit($request, 'service.game_console_opened', 'service', $id, ['commands' => $canCommand]);

        return Response::json(['url' => $session['url']]);
    }

    private function consoleService(Request $request, int $id): ?Service
    {
        $service = $this->access->find($this->user($request), $id);

        return $service !== null && $this->console->supports($service) ? $service : null;
    }
}
