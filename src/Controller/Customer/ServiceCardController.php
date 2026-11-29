<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Account\TeamService;
use Nebrix\Dashboard\ServiceLabels;
use Nebrix\Dashboard\Sparklines;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Security\RateLimiter;
use Nebrix\Security\ValidationException;
use Psr\Log\LoggerInterface;

/**
 * Per-card data and settings of the service cards: mini graphs and the
 * customer's labels (nickname, color, tags). Every lookup goes through
 * TeamService: own services or services shared with the user.
 */
final class ServiceCardController extends Controller
{
    private const SPARKLINES_PER_WINDOW = 240;
    private const WINDOW_SECONDS = 300;
    private const LABEL_CHANGES_PER_WINDOW = 60;
    private const LABEL_WINDOW_SECONDS = 600;
    /** Pages a label change returns to. */
    private const RETURN_PATHS = ['/services', '/dashboard'];

    public function __construct(
        private readonly TeamService $team,
        private readonly Sparklines $sparklines,
        private readonly ServiceLabels $labels,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Mini graphs: own services and those shared with "services.view" (like the resource graphs). */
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

    /**
     * Labels of a service. The owner and team members with the permission
     * "services.manage" may change them; members who may only view the
     * service see them but get 403; everybody else 404.
     */
    public function labels(Request $request, int $id): Response
    {
        $user = $this->user($request);
        $service = $this->team->service($id, $user, 'services.view') ?? throw HttpException::notFound();
        if ($service->userId !== $user->id && !in_array('services.manage', $this->team->sharedPermissions($service, $user), true)) {
            throw HttpException::forbidden();
        }
        $back = in_array($request->string('return_to'), self::RETURN_PATHS, true) ? $request->string('return_to') : '/services';
        if (!$this->limiter->attempt('dash-labels:' . $user->id, self::LABEL_CHANGES_PER_WINDOW, self::LABEL_WINDOW_SECONDS)) {
            $this->flash($request, 'error', 'Too many changes. Please wait a moment and try again.');

            return $this->redirect($back);
        }
        $tags = $request->input('tags', '');
        try {
            $labels = $this->labels->save($service->id, $request->input('nickname'), $request->input('color'), is_array($tags) ? array_values($tags) : (is_string($tags) ? $tags : ''), $user->id);
        } catch (ValidationException $exception) {
            $this->flash($request, 'error', $exception->first());

            return $this->redirect($back);
        }
        $this->audit($request, 'service.labels_updated', 'service', $service->id, [
            'nickname' => $labels['nickname'] !== null, 'color' => $labels['color'], 'tags' => count($labels['tags']),
        ]);
        $this->flash($request, 'success', 'The label of the service has been saved.');

        return $this->redirect($back);
    }
}
