<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Game\SoftwareChangeService;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Live\ServiceAccess;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Security\RateLimiter;
use Nebrix\Service\Service;

/**
 * "Change software" of a game server (customers): the owner and team
 * members with the manage permission (if the owner's customer group may
 * manage services) choose another server software of the game; the server
 * is reinstalled by a queued job. Everyone else gets 404. Refused while
 * another task of the server runs; rate-limited and audit-logged.
 */
final class GameSoftwareController extends Controller
{
    /** Same limiter key and limit as the reinstall action of the service page (Customer\ServiceController::action()). */
    private const REINSTALL_LIMIT_KEY = 'service-reinstall:';

    private const REINSTALLS_PER_HOUR = 3;

    public function __construct(
        private readonly ServiceAccess $access,
        private readonly SoftwareChangeService $changes,
        private readonly RateLimiter $limiter,
        private readonly IntegrationManager $integrations,
    ) {
    }

    public function show(Request $request, int $id): Response
    {
        $service = $this->resolve($request, $id);

        return $this->render($request, 'customer/services/software.twig', [
            'service' => $service,
            'current' => $this->changes->current($service),
            'choices' => $this->changes->choices($service),
            'blocker' => $this->changes->blocker($service),
            'repair' => $this->changes->needsRepair($service),
            'history' => $this->changes->history($service),
            'backup' => $this->backupOffered($service),
        ]);
    }

    public function change(Request $request, int $id): Response
    {
        $service = $this->resolve($request, $id);
        $data = $this->validate($request, ['variant' => 'required|int|min:1|max:4294967295', 'confirm' => 'bool'], ['variant' => 'Server software']);
        if ($data['confirm'] !== true) {
            throw \Nebrix\Security\ValidationException::withMessages(['confirm' => 'Please confirm that the server will be reinstalled.']);
        }
        // A change reinstalls the server: it shares the budget of the reinstall action (3 per hour and
        // server), and only changes that are really queued count (refused requests cannot lock anyone out).
        if ($this->limiter->tooManyAttempts(self::REINSTALL_LIMIT_KEY . $id, self::REINSTALLS_PER_HOUR)) {
            throw HttpException::tooManyRequests('Too many changes of the server software. Please try again later.');
        }
        try {
            $this->changes->request($service, (int) $data['variant'], $this->user($request)->id, false, $request->clientIp());
        } catch (ServiceStateException $exception) {
            $this->flash($request, 'error', $exception->getMessage());

            return $this->redirect('/services/' . $id . '/software');
        }
        $this->limiter->hit(self::REINSTALL_LIMIT_KEY . $id, 3600);
        $this->flash($request, 'success', 'The server software is being changed. The server is reinstalled; this page shows the progress.');

        return $this->redirect('/services/' . $id);
    }

    /** An own or shared service the user may manage, whose server software can be changed. */
    private function resolve(Request $request, int $id): Service
    {
        $user = $this->user($request);
        $service = $this->access->find($user, $id, 'services.manage');
        if ($service === null || !$this->access->mayManage($user, $service) || !$this->changes->supports($service)) {
            throw HttpException::notFound();
        }

        return $service;
    }

    /** Backups can be made from the service page (limit and client API key). */
    private function backupOffered(Service $service): bool
    {
        if ((int) $service->config('backups', 0) < 1 || $service->integrationId === null) {
            return false;
        }
        try {
            return $this->integrations->get($service->integrationId)->hasSecret('client_api_key');
        } catch (IntegrationException) {
            return false;
        }
    }
}
