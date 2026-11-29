<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Live\LiveResponses;
use Nebrix\Live\LiveStatus;

/**
 * Live status of the signed-in user's services (own and shared with
 * "services.view"): a server-sent events stream and a JSON snapshot for
 * browsers without streams (polling fallback).
 */
final class LiveController extends Controller
{
    public function __construct(
        private readonly LiveStatus $status,
        private readonly LiveResponses $responses,
    ) {
    }

    public function stream(Request $request): Response
    {
        $user = $this->user($request);

        return $this->responses->stream($request, $user, $this->status->scopeFor($user));
    }

    public function status(Request $request): Response
    {
        $user = $this->user($request);

        return $this->responses->snapshot($user, $this->status->scopeFor($user));
    }
}
