<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Http\SecurityHeaders;
use Nebrix\Integration\IntegrationException;
use Nebrix\Provisioning\ProvisionerRegistry;
use Nebrix\Provisioning\ServiceActionRunner;
use Nebrix\Provisioning\ServiceManager;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\RemoteConsole\ConsoleSessions;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use RuntimeException;

final class ServiceController extends Controller
{
    public function __construct(
        private readonly ServiceRepository $services,
        private readonly ServiceManager $manager,
        private readonly ProvisionerRegistry $provisioners,
        private readonly Connection $db,
        private readonly ServiceActionRunner $runner,
        private readonly ConsoleSessions $consoles,
        private readonly Config $config,
        private readonly \Nebrix\Service\ServiceChangeService $changes,
        private readonly \Nebrix\Repository\UserRepository $users,
    ) {
    }

    public function index(Request $request): Response
    {
        $filters = [
            'status' => in_array($request->string('status'), ['pending', 'provisioning', 'active', 'suspended', 'terminated', 'failed', 'cancelled'], true) ? $request->string('status') : '',
            'category' => ProductCategory::exists($request->string('category')) ? $request->string('category') : '',
            'search' => mb_substr($request->string('search'), 0, 100),
        ];
        $page = $this->page($request);

        return $this->render($request, 'admin/services/index.twig', [
            'result' => $this->services->paginate($filters, $page),
            'filters' => $filters,
            'categories' => ProductCategory::labels(),
            'page' => $page,
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $service = $this->find($id);
        $live = null;
        $liveError = null;
        $remoteActions = [];
        if ($service->isActive() && $this->provisioners->supportsService($service)) {
            try {
                $live = $this->provisioners->for($service->category)->status($service);
                $this->container->get(\Nebrix\Live\PowerState::class)->record($service->id, $live['state'] ?? null, 'page');
                $remoteActions = $this->runner->available($service);
            } catch (IntegrationException $exception) {
                $liveError = $exception->getMessage();
            }
        }

        $config = $service->config;
        unset($config['_options']);

        return $this->render($request, 'admin/services/show.twig', [
            'service' => $service,
            'config' => $config,
            'options' => $service->config['_options'] ?? [],
            'customer' => $this->db->fetchOne('SELECT `id`, `email`, `first_name`, `last_name` FROM `nx_users` WHERE `id` = ?', [$service->userId]),
            'integration' => $service->integrationId !== null ? $this->db->fetchOne('SELECT `id`, `name`, `type` FROM `nx_integrations` WHERE `id` = ?', [$service->integrationId]) : null,
            'invoices' => $this->db->fetchAll('SELECT * FROM `nx_invoices` WHERE `service_id` = ? ORDER BY `id` DESC', [$id]),
            'jobs' => $this->db->fetchAll(
                "SELECT `id`, `type`, `status`, `attempts`, `max_attempts`, `last_error`, `updated_at` FROM `nx_jobs`
                 WHERE `unique_key` LIKE ? OR `unique_key` LIKE ? ORDER BY `id` DESC LIMIT 20",
                ['service.%:' . $id, 'service.%:' . $id . ':%'],
            ),
            'live' => $live,
            'live_error' => $liveError,
            'automated' => $this->provisioners->supportsService($service),
            'remote_actions' => $remoteActions,
            'console' => $this->consoles->supports($service),
            'package_history' => $this->changes->history($id),
            'package_open' => $this->changes->openChange($id),
            'package_targets' => $this->can($request, Permission::SERVICES_MANAGE) && ($owner = $this->users->find($service->userId)) !== null
                ? $this->changes->adminTargets($service, $owner) : [],
            // Graphs and additional IPv4 addresses (server self-service).
            'server_features' => $this->container->get(\Nebrix\Server\ServerFeatures::class)->forService($service),
            // Booked add-ons (orders area).
            'service_addons' => $this->container->get(\Nebrix\Service\Addon\AddonRepository::class)->forService($id),
            // Status, power state and task progress, updated live by live.js (live area).
            'live_state' => $this->container->get(\Nebrix\Live\LiveStatus::class)->forService($id),
            'game_console' => $this->container->get(\Nebrix\Live\GameConsole::class)->supports($service),
            // Server software of game servers (games area): "Change software".
            'software_change' => $this->container->get(\Nebrix\Game\SoftwareChangeService::class)->supports($service),
        ]);
    }

    /**
     * Staff change the package: like a customer (upgrade invoice / downgrade
     * at the end of the period) or at once without invoice (also needs
     * invoices.manage, because it changes the price).
     */
    public function changePackage(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->find($id);
        $data = $this->validate($request, ['product_id' => 'required|int|min:1', 'mode' => 'required|in:invoice,free']);
        $free = $data['mode'] === 'free';
        if ($free) {
            $this->authorize($request, Permission::INVOICES_MANAGE);
        }
        $owner = $this->users->find($service->userId) ?? throw HttpException::notFound();
        try {
            $result = $this->changes->request($service, $owner, (int) $data['product_id'], $this->user($request)->id, $request->clientIp(), true, $free);
            $this->flash($request, 'success', match ($result['status']) {
                \Nebrix\Service\ServiceChangeService::PENDING_PAYMENT => 'The upgrade invoice has been created; the package changes when it is paid.',
                \Nebrix\Service\ServiceChangeService::SCHEDULED => 'The package change has been scheduled for the end of the paid period.',
                default => 'The package is being changed.',
            });
        } catch (\Nebrix\Service\ServiceChangeException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('/admin/services/' . $id);
    }

    public function withdrawPackageChange(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        try {
            $this->changes->withdraw($this->find($id), $this->user($request)->id, $request->clientIp());
            $this->flash($request, 'success', 'The package change has been withdrawn.');
        } catch (\Nebrix\Service\ServiceChangeException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('/admin/services/' . $id);
    }

    public function retryPackageChange(Request $request, int $id, int $change): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $this->find($id);
        $belongs = $this->db->fetchValue('SELECT `id` FROM `nx_service_changes` WHERE `id` = ? AND `service_id` = ?', [$change, $id]) !== null;
        if (!$belongs) {
            throw HttpException::notFound();
        }
        $this->flash($request, ...($this->changes->retry($change, $this->user($request)->id, $request->clientIp())
            ? ['success', 'The package change is being retried.']
            : ['warning', 'Only failed package changes can be retried.']));

        return $this->redirect('/admin/services/' . $id);
    }

    public function console(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->find($id);
        if (!$this->consoles->supports($service)) {
            throw HttpException::notFound();
        }

        $url = parse_url($this->config->string('console.ws_url'));
        $origin = sprintf('%s://%s%s', $url['scheme'] ?? 'wss', $url['host'] ?? 'localhost', isset($url['port']) ? ':' . $url['port'] : '');
        $response = $this->render($request, 'admin/services/console.twig', ['service' => $service]);
        $response->setHeader('Content-Security-Policy', SecurityHeaders::contentSecurityPolicy(['connect-src' => [$origin]]));

        return $response;
    }

    public function consoleSession(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->find($id);
        try {
            $session = $this->consoles->open($service, $this->user($request), $request->clientIp());
        } catch (IntegrationException|ServiceStateException $exception) {
            return Response::json(['error' => mb_substr($exception->getMessage(), 0, 200)], 502);
        }
        $this->audit($request, 'service.console_opened_by_staff', 'service', $id);

        return Response::json(['url' => $session['url'], 'password' => $session['password']]);
    }

    /** Provisioner actions (power, reinstall, …) executed by staff. */
    public function remote(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->find($id);
        $data = $this->validate($request, ['action' => 'required|alpha_dash|max:30']);

        try {
            $result = $this->runner->run($service, (string) $data['action'], $request->all(), $this->user($request)->id, $request->clientIp());
            if ($result['redirect'] !== null) {
                return $this->render($request, 'admin/services/sso.twig', ['service' => $service, 'url' => $result['redirect']]);
            }
            $this->flash($request, 'success', $result['message']);
        } catch (ServiceStateException|IntegrationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('/admin/services/' . $id);
    }

    public function credentials(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->find($id);
        $this->audit($request, 'service.credentials_viewed_by_staff', 'service', $id);

        return $this->render($request, 'admin/services/credentials.twig', ['service' => $service, 'credentials' => $this->services->credentials($service)]);
    }

    public function action(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::SERVICES_MANAGE);
        $service = $this->find($id);
        $data = $this->validate($request, [
            'action' => 'required|in:retry,suspend,unsuspend,terminate,activate,due_date',
            'reason' => 'nullable|string|max:255',
            'external_id' => 'nullable|string|max:191',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:255',
            'access_info' => 'nullable|string|max:2000',
            'next_due_at' => 'nullable|date',
        ]);
        $actor = $this->user($request)->id;
        if ($data['action'] === 'due_date') {
            // Moving the due date gives (or takes) paid time – a billing decision.
            $this->authorize($request, Permission::INVOICES_MANAGE);
        }

        try {
            switch ($data['action']) {
                case 'retry':
                    $this->manager->retryProvisioning($service, $actor);
                    $message = 'Provisioning has been queued again.';
                    break;
                case 'suspend':
                    $this->manager->suspend($service, (string) ($data['reason'] ?: 'Suspended by staff'), $actor);
                    $message = 'The service is being suspended.';
                    break;
                case 'unsuspend':
                    $this->manager->unsuspend($service, $actor);
                    $message = 'The service is being reactivated.';
                    break;
                case 'terminate':
                    if ($request->string('confirm') !== 'TERMINATE') {
                        throw new RuntimeException('Type TERMINATE to confirm the termination.');
                    }
                    $this->manager->terminate($service, $actor, (string) ($data['reason'] ?: 'Terminated by staff'));
                    $message = 'The service is being terminated.';
                    break;
                case 'activate':
                    $credentials = array_filter([
                        'username' => $data['username'],
                        'password' => $data['password'],
                        'info' => $data['access_info'],
                    ], static fn ($v): bool => $v !== null && $v !== '');
                    $this->manager->activateManually($service, $credentials, $data['external_id'], $actor);
                    $message = 'The service has been activated.';
                    break;
                default: // due_date
                    if ($data['next_due_at'] === null) {
                        throw new RuntimeException('Enter a due date.');
                    }
                    $this->services->update($id, ['next_due_at' => $data['next_due_at'] . ' 00:00:00']);
                    $this->audit($request, 'service.due_date_changed', 'service', $id, ['next_due_at' => $data['next_due_at']]);
                    $message = 'Due date updated.';
            }
            $this->flash($request, 'success', $message);
        } catch (\PDOException $exception) {
            throw $exception; // database errors: generic error page, details only in the log
        } catch (RuntimeException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('/admin/services/' . $id);
    }

    private function find(int $id): Service
    {
        return $this->services->find($id) ?? throw HttpException::notFound();
    }
}
