<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Live\Mods\ModInstaller;
use Nebrix\Live\Mods\ModrinthClient;
use Nebrix\Live\ServiceAccess;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Security\RateLimiter;
use Nebrix\Service\Service;
use Psr\Log\LoggerInterface;

/**
 * Mod/plugin installer of Minecraft servers (Modrinth). Only for owners and
 * team members with the manage permission (customer group permitting);
 * searches, installs and removals are rate-limited, changes audit-logged.
 */
final class ModController extends Controller
{
    public function __construct(
        private readonly ServiceAccess $access,
        private readonly ModInstaller $installer,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function index(Request $request, int $id): Response
    {
        [$service, $settings] = $this->resolve($request, $id);
        $query = mb_substr(trim($request->string('q')), 0, 100);
        $page = $this->page($request);
        $results = null;
        $error = null;
        if ($query !== '' || $request->query('browse') === '1') {
            if (!$this->limiter->attempt('mod-search:' . $this->user($request)->id, 30, 60)) {
                throw HttpException::tooManyRequests();
            }
            try {
                $results = $this->installer->search($settings, $query, min($page, 50));
            } catch (IntegrationException $exception) {
                $this->logger->warning('Modrinth search failed', ['service' => $id, 'message' => $exception->getMessage()]);
                $error = 'Modrinth cannot be reached right now. Please try again later.';
            }
        }

        return $this->render($request, 'customer/services/mods.twig', [
            'service' => $service,
            'settings' => $settings,
            'loader_label' => ModInstaller::LOADER_LABELS[$settings['loader']] ?? $settings['loader'],
            'query' => $query,
            'page' => $page,
            'results' => $results,
            'search_error' => $error,
            'installed' => $this->installer->installed($service),
        ]);
    }

    public function install(Request $request, int $id): Response
    {
        [$service] = $this->resolve($request, $id);
        $data = $this->validate($request, ['project' => 'required|string|max:16']);
        $project = (string) $data['project'];
        if (!ModrinthClient::isId($project)) {
            throw HttpException::notFound();
        }
        if (!$this->limiter->attempt('mod-install:' . $id, 10, 600)) {
            throw HttpException::tooManyRequests();
        }

        try {
            $result = $this->installer->install($service, $project, $this->user($request)->id, $request->clientIp());
            $this->flash($request, 'success', 'The file has been installed. Restart the server to load it.');
            if ($result['dependencies'] > 0) {
                $this->flash($request, 'warning', 'This project needs further mods or plugins. Install them as well (see its page on Modrinth).');
            }
        } catch (ServiceStateException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        } catch (IntegrationException $exception) {
            $this->logger->warning('Mod installation failed', ['service' => $id, 'project' => $project, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'The file could not be installed. Please try again later or contact support.');
        }

        return $this->redirect('/services/' . $id . '/mods');
    }

    public function remove(Request $request, int $id, int $mod): Response
    {
        [$service] = $this->resolve($request, $id);
        if (!$this->limiter->attempt('mod-remove:' . $id, 20, 600)) {
            throw HttpException::tooManyRequests();
        }
        try {
            $this->installer->remove($service, $mod, $this->user($request)->id, $request->clientIp());
            $this->flash($request, 'success', 'The file has been removed. Restart the server to unload it.');
        } catch (ServiceStateException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        } catch (IntegrationException $exception) {
            $this->logger->warning('Mod removal failed', ['service' => $id, 'mod' => $mod, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'The file could not be removed. Please try again later or contact support.');
        }

        return $this->redirect('/services/' . $id . '/mods');
    }

    /**
     * An own or shared service the user may manage, with the installer available.
     *
     * @return array{0: Service, 1: array{loader: string, loaders: list<string>, directory: string, game_version: string|null}}
     */
    private function resolve(Request $request, int $id): array
    {
        $user = $this->user($request);
        $service = $this->access->find($user, $id, 'services.manage');
        if ($service === null || !$this->access->mayManage($user, $service)) {
            throw HttpException::notFound();
        }
        $settings = $this->installer->settingsFor($service) ?? throw HttpException::notFound();

        return [$service, $settings];
    }
}
