<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Live\LiveResponses;
use Nebrix\Live\LiveScope;
use Nebrix\Service\ServiceRepository;

/**
 * Live status and task progress of one service on the admin service page
 * (route permission services.view).
 */
final class ServiceLiveController extends Controller
{
    public function __construct(
        private readonly ServiceRepository $services,
        private readonly LiveResponses $responses,
    ) {
    }

    public function stream(Request $request, int $id): Response
    {
        return $this->responses->stream($request, $this->user($request), $this->scope($id));
    }

    public function status(Request $request, int $id): Response
    {
        return $this->responses->snapshot($this->user($request), $this->scope($id));
    }

    private function scope(int $id): LiveScope
    {
        $service = $this->services->find($id) ?? throw HttpException::notFound();

        return LiveScope::forService($service->id);
    }
}
