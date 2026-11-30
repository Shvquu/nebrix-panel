<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Game\SoftwareChangeService;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;

/**
 * "Change software" of a game server for staff (services.manage, checked
 * by the route and again here): the same flow as for customers – another
 * server software of the game, reinstall by a queued job, refused while
 * another task runs – recorded as a staff change in the audit log.
 */
final class GameSoftwareController extends Controller
{
    public function __construct(
        private readonly ServiceRepository $services,
        private readonly SoftwareChangeService $changes,
    ) {
    }

    public function show(Request $request, int $id): Response
    {
        $service = $this->resolve($request, $id);

        return $this->render($request, 'admin/services/software.twig', [
            'service' => $service,
            'current' => $this->changes->current($service),
            'choices' => $this->changes->choices($service),
            'blocker' => $this->changes->blocker($service),
            'repair' => $this->changes->needsRepair($service),
            'history' => $this->changes->history($service, 20),
            'backup' => (int) $service->config('backups', 0) > 0,
        ]);
    }

    public function change(Request $request, int $id): Response
    {
        $service = $this->resolve($request, $id);
        $data = $this->validate($request, ['variant' => 'required|int|min:1|max:4294967295', 'confirm' => 'bool'], ['variant' => 'Server software']);
        if ($data['confirm'] !== true) {
            throw \Nebrix\Security\ValidationException::withMessages(['confirm' => 'Please confirm that the server will be reinstalled.']);
        }
        try {
            $this->changes->request($service, (int) $data['variant'], $this->user($request)->id, true, $request->clientIp());
        } catch (ServiceStateException $exception) {
            $this->flash($request, 'error', $exception->getMessage());

            return $this->redirect('/admin/services/' . $id . '/software');
        }
        $this->flash($request, 'success', 'The server software is being changed. The server is reinstalled; this page shows the progress.');

        return $this->redirect('/admin/services/' . $id);
    }

    private function resolve(Request $request, int $id): Service
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->services->find($id);
        if ($service === null || !$this->changes->supports($service)) {
            throw HttpException::notFound();
        }

        return $service;
    }
}
