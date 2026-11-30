<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameVariantRepository;
use Nebrix\Game\GameVariantService;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Security\ValidationException;
use Nebrix\Security\Validator;
use Nebrix\View\Translator;
use Psr\Log\LoggerInterface;

/**
 * Server software of a game (Admin → Games → game → "Server software"):
 * saves the Pterodactyl eggs staff chose as variants and refreshes them
 * from the panel. Loading the egg list happens on the game page itself
 * (GameController::edit with ?software=load). Changes need products.manage
 * and are audit-logged; Pterodactyl errors are logged and shown
 * generically.
 */
final class GameVariantController extends Controller
{
    public function __construct(
        private readonly GameRepository $games,
        private readonly GameVariantService $service,
        private readonly Translator $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function save(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $game = $this->games->find($id) ?? throw HttpException::notFound();
        $rows = [];
        $posted = $request->input('rows');
        foreach (is_array($posted) ? array_slice($posted, 0, 300, true) : [] as $key => $row) {
            if (!is_string($key) || preg_match('/^\d{1,10}-\d{1,10}$/', $key) !== 1 || !is_array($row)) {
                continue;
            }
            $data = Validator::validate($row, [
                'offered' => 'bool',
                'name' => 'nullable|string|max:100',
                'description' => 'nullable|string|max:300',
                'sort' => 'nullable|int|min:-1000|max:1000',
                'min_memory_gb' => 'nullable|int|min:0|max:1024',
                'docker_image' => 'nullable|string|max:255',
                'mod_loader' => 'nullable|in:' . implode(',', GameVariantRepository::MOD_LOADERS),
                'nest' => 'nullable|int|min:1|max:4294967295',
            ], ['name' => 'Display name', 'description' => 'Short description', 'sort' => 'Sort order', 'min_memory_gb' => 'Minimum memory', 'docker_image' => 'Docker image', 'mod_loader' => 'Mod installer']);
            $rows[$key] = [
                'offered' => (bool) $data['offered'],
                'name' => $data['name'] !== null ? (string) $data['name'] : null,
                'description' => $data['description'] !== null ? (string) $data['description'] : null,
                'sort' => $data['sort'] !== null ? (int) $data['sort'] : null,
                'min_memory_gb' => $data['min_memory_gb'] !== null ? (int) $data['min_memory_gb'] : null,
                'docker_image' => $data['docker_image'] !== null ? (string) $data['docker_image'] : null,
                'mod_loader' => $data['mod_loader'] !== null ? (string) $data['mod_loader'] : null,
                'nest' => $data['nest'] !== null ? (int) $data['nest'] : null,
            ];
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['variants' => 'Load the eggs from Pterodactyl first.']);
        }
        $default = $request->string('default');

        try {
            $counts = $this->service->saveSelection($id, $rows, $default !== '' ? $default : null);
        } catch (IntegrationException $exception) {
            $this->logger->warning('Game variants could not be saved', ['game' => $id, 'message' => $exception->getMessage()]);
            $this->flash($request, 'error', 'Pterodactyl could not be reached or answered with an error. Details are in the log.');

            return $this->redirect('/admin/games/' . $id . '#software');
        }
        $this->audit($request, 'game.variants_saved', 'game', $id, ['slug' => $game['slug']] + $counts);
        $this->flash($request, 'success', $this->translator->translate('Server software saved: :created added, :updated updated, :deactivated deactivated.', array_map('strval', $counts)));

        return $this->redirect('/admin/games/' . $id . '#software');
    }

    public function sync(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $game = $this->games->find($id) ?? throw HttpException::notFound();
        $result = $this->service->sync($id);
        $this->audit($request, 'game.variants_synced', 'game', $id, ['slug' => $game['slug'], 'updated' => $result['updated'], 'unavailable' => $result['unavailable'], 'failed' => count($result['failed'])]);
        if ($result['failed'] !== []) {
            $this->flash($request, 'error', 'Pterodactyl could not be reached or answered with an error. Details are in the log.');
        }
        $this->flash($request, $result['unavailable'] > 0 ? 'warning' : 'success', $this->translator->translate('Synchronised with Pterodactyl: :updated updated, :unavailable no longer available.', ['updated' => (string) $result['updated'], 'unavailable' => (string) $result['unavailable']]));

        return $this->redirect('/admin/games/' . $id . '#software');
    }
}
