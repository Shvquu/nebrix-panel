<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Game\GameVariantService;
use Nebrix\Game\PresetImportException;
use Nebrix\Game\PresetImporter;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\Integration;
use Nebrix\Integration\IntegrationException;
use Nebrix\Security\ValidationException;
use Nebrix\View\Translator;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Admin → Games → "Import preset": creates the games, server software and
 * products of the game catalog preset (resources/games/preset.php) for a
 * Pterodactyl integration. Always previewed first; nothing existing is
 * overwritten. Needs products.manage; the import is audit-logged.
 */
final class GamePresetController extends Controller
{
    public function __construct(
        private readonly PresetImporter $importer,
        private readonly GameVariantService $panels,
        private readonly Translator $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function show(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);

        return $this->screen($request, ['integration_id' => (string) (array_key_first($this->panels->panels()) ?? ''), 'location_id' => ''], null, null);
    }

    public function preview(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        [$integration, $location, $input] = $this->input($request);
        try {
            $preview = $this->importer->preview($integration, $location);
        } catch (IntegrationException $exception) {
            $this->logger->warning('Game preset preview failed', ['integration' => $integration->id, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'Pterodactyl could not be reached or answered with an error. Details are in the log.');

            return $this->screen($request, $input, null, null);
        } catch (PresetImportException $exception) {
            $this->flash($request, 'error', $exception->getMessage());

            return $this->screen($request, $input, null, null);
        } catch (\Throwable $exception) {
            // e.g. database errors: details only in the log
            $this->logger->error('Game preset preview failed', ['integration' => $integration->id, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'The preset could not be processed. Details are in the log.');

            return $this->screen($request, $input, null, null);
        }

        return $this->screen($request, $input, $preview, null);
    }

    public function import(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        [$integration, $location, $input] = $this->input($request);
        try {
            $result = $this->importer->apply($integration, $location, $this->user($request)->id, $request->clientIp());
        } catch (IntegrationException $exception) {
            $this->logger->warning('Game preset import failed', ['integration' => $integration->id, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'Pterodactyl could not be reached or answered with an error. Details are in the log.');

            return $this->redirect('/admin/games/preset');
        } catch (PresetImportException $exception) {
            $this->flash($request, 'error', $exception->getMessage());

            return $this->redirect('/admin/games/preset');
        } catch (RuntimeException $exception) {
            $this->logger->error('Game preset import failed', ['integration' => $integration->id, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'The preset could not be processed. Details are in the log.');

            return $this->redirect('/admin/games/preset');
        }
        $this->flash($request, 'success', $this->translator->translate(':games games and :products products created, :skipped games skipped.', [
            'games' => (string) $result['created']['games'], 'products' => (string) $result['created']['products'], 'skipped' => (string) $result['counts']['games_skipped'],
        ]));

        return $this->screen($request, $input, null, $result);
    }

    /**
     * @param array<string, string> $input
     * @param array<string, mixed>|null $preview
     * @param array<string, mixed>|null $result
     */
    private function screen(Request $request, array $input, ?array $preview, ?array $result): Response
    {
        return $this->render($request, 'admin/games/preset.twig', [
            'integrations' => $this->panels->panels(),
            'input' => $input,
            'preview' => $preview,
            'result' => $result,
            'games' => count($this->importer->preset()['games']),
        ]);
    }

    /**
     * @return array{0: Integration, 1: int|null, 2: array<string, string>}
     */
    private function input(Request $request): array
    {
        $data = $this->validate($request, [
            'integration_id' => 'required|int|min:1',
            'location_id' => 'nullable|int|min:1|max:4294967295',
        ], ['integration_id' => 'Pterodactyl integration', 'location_id' => 'Location ID']);
        $integration = $this->panels->panel((int) $data['integration_id']) ?? throw ValidationException::withMessages(['integration_id' => 'Choose an active Pterodactyl integration.']);
        $location = $data['location_id'] !== null ? (int) $data['location_id'] : null;

        return [$integration, $location, ['integration_id' => (string) $integration->id, 'location_id' => $location !== null ? (string) $location : '']];
    }
}
