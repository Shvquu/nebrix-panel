<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\ValidationException;
use Nebrix\Security\Validator;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Game catalog (Admin → Games): the games customers choose before they
 * order a game server, with texts, cover image and the Pterodactyl mapping.
 * Viewing needs products.view, changes products.manage (re-checked here);
 * every change is audit-logged. A game that products or services refer to
 * cannot be deleted – deactivate it instead.
 */
final class GameController extends Controller
{
    public function __construct(
        private readonly GameRepository $games,
        private readonly GameImageStore $images,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->render($request, 'admin/games/index.twig', ['games' => $this->games->all()]);
    }

    public function create(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);

        return $this->form($request, null);
    }

    public function edit(Request $request, int $id): Response
    {
        return $this->form($request, $this->games->find($id) ?? throw HttpException::notFound());
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $data = $this->input($request, 0);
        $image = $this->uploadedImage($request);
        $id = $this->games->save(null, $data, $image !== null ? ['image' => $image] : []);
        $this->audit($request, 'game.created', 'game', $id, ['slug' => $data['slug'], 'active' => $data['is_active'], 'egg_id' => $data['egg_id']]);
        $this->flash($request, 'success', 'Game saved.');

        return $this->redirect('/admin/games/' . $id);
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $game = $this->games->find($id) ?? throw HttpException::notFound();
        $data = $this->input($request, $id);
        $image = $this->uploadedImage($request);
        $extra = [];
        if ($image !== null || $request->string('remove_image') === '1') {
            $extra['image'] = $image;
        }
        $this->games->save($id, $data, $extra);
        if (array_key_exists('image', $extra) && $game['image'] !== null) {
            $this->images->delete((string) $game['image']);
        }
        $this->audit($request, 'game.updated', 'game', $id, ['slug' => $data['slug'], 'active' => $data['is_active'], 'egg_id' => $data['egg_id'], 'nest_id' => $data['nest_id'], 'query' => $data['query_protocol']]);
        $this->flash($request, 'success', 'Game saved.');
        if ($this->games->productsBelowMinimum(['id' => $id] + $data) !== []) {
            $this->flash($request, 'warning', 'Some products of this game are below its minimum resources. They are listed on this page.');
        }

        return $this->redirect('/admin/games/' . $id);
    }

    public function delete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $game = $this->games->find($id) ?? throw HttpException::notFound();
        $usage = $this->games->usage($id);
        if ($usage['products'] > 0 || $usage['services'] > 0) {
            $this->flash($request, 'error', 'Products or services use this game. Deactivate it instead.');

            return $this->redirect('/admin/games/' . $id);
        }
        $this->games->delete($id);
        $this->images->delete($game['image'] !== null ? (string) $game['image'] : null);
        $this->audit($request, 'game.deleted', 'game', $id, ['slug' => $game['slug']]);
        $this->flash($request, 'success', 'Game deleted.');

        return $this->redirect('/admin/games');
    }

    /**
     * @param array<string, mixed>|null $game
     */
    private function form(Request $request, ?array $game): Response
    {
        return $this->render($request, 'admin/games/form.twig', [
            'game' => $game,
            'usage' => $game !== null ? $this->games->usage((int) $game['id']) : null,
            'below_minimum' => $game !== null ? $this->games->productsBelowMinimum($game) : [],
            'products' => $game !== null ? $this->container->get(\Nebrix\Database\Connection::class)->fetchAll(
                'SELECT `id`, `name`, `is_active`, `is_visible` FROM `nx_products` WHERE `game_id` = ? ORDER BY `sort_order`, `price` LIMIT 200',
                [(int) $game['id']],
            ) : [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request, int $id): array
    {
        $data = $this->validate($request, [
            'name' => 'required|string|max:100',
            'slug' => 'required|slug|max:60',
            'short_description' => 'nullable|string|max:300',
            'description' => 'nullable|string|max:20000',
            'sort_order' => 'nullable|int|min:-1000|max:1000',
            'is_active' => 'bool',
            'nest_id' => 'nullable|int|min:1|max:4294967295',
            'egg_id' => 'nullable|int|min:1|max:4294967295',
            'docker_image' => 'nullable|string|max:255|regex:/^[A-Za-z0-9._\/:@-]*$/',
            'environment' => 'nullable|json|max:5000',
            'min_memory_gb' => 'nullable|int|min:0|max:1024',
            'min_disk_gb' => 'nullable|int|min:0|max:10240',
            'min_cpu_cores' => 'nullable|int|min:0|max:128',
            'startup_notes' => 'nullable|string|max:2000',
            'query_protocol' => 'nullable|in:minecraft,source',
            'query_port_offset' => 'nullable|int|min:-1000|max:1000',
            'mods_enabled' => 'bool',
            'mod_loader' => 'nullable|in:paper,purpur,spigot,bukkit,folia,fabric,quilt,forge,neoforge',
            'mod_game_version' => 'nullable|string|max:20|regex:/^(1\.\d{1,2}(\.\d{1,2})?)?$/',
        ], [
            'slug' => 'Address', 'short_description' => 'Short description', 'description' => 'Description', 'nest_id' => 'Nest ID', 'egg_id' => 'Egg ID',
            'docker_image' => 'Docker image', 'environment' => 'Environment', 'min_memory_gb' => 'Minimum memory', 'min_disk_gb' => 'Minimum disk',
            'min_cpu_cores' => 'Minimum CPU cores', 'startup_notes' => 'Notes for the start',
            'query_protocol' => 'Status query', 'query_port_offset' => 'Query port offset', 'mod_loader' => 'Server software', 'mod_game_version' => 'Minecraft version',
        ]);
        if ($data['mods_enabled'] && ($data['mod_loader'] ?? '') === '') {
            throw new ValidationException(['mod_loader' => ['Choose the server software for the mod installer.']], Validator::safeInput($request->all()));
        }
        if ($this->games->slugExists((string) $data['slug'], $id)) {
            throw new ValidationException(['slug' => ['Another game already uses this address.']], Validator::safeInput($request->all()));
        }
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $environment = $text($data['environment']);
        if ($environment !== null) {
            // Only an object of variable names and scalar values (as in the product settings).
            $decoded = json_decode($environment, true);
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded)) || str_starts_with(ltrim($environment), '[')) {
                throw new ValidationException(['environment' => ['Enter a JSON object, e.g. {"VERSION": "latest"}.']], Validator::safeInput($request->all()));
            }
            foreach ($decoded as $key => $value) {
                if (!is_string($key) || preg_match('/^[A-Za-z0-9_]{1,191}$/', $key) !== 1 || !(is_scalar($value) || $value === null)) {
                    throw new ValidationException(['environment' => ['Enter a JSON object, e.g. {"VERSION": "latest"}.']], Validator::safeInput($request->all()));
                }
            }
        }
        $positive = static fn (mixed $value, int $factor): ?int => $value !== null && (int) $value > 0 ? (int) $value * $factor : null;

        return [
            'name' => trim((string) $data['name']),
            'slug' => (string) $data['slug'],
            'short_description' => $text($data['short_description']),
            'description' => $text($data['description']),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $data['is_active'] ? 1 : 0,
            'nest_id' => $data['nest_id'] !== null ? (int) $data['nest_id'] : null,
            'egg_id' => $data['egg_id'] !== null ? (int) $data['egg_id'] : null,
            'docker_image' => $text($data['docker_image']),
            'environment' => $environment,
            'min_memory_mb' => $positive($data['min_memory_gb'], 1024),
            'min_disk_mb' => $positive($data['min_disk_gb'], 1024),
            'min_cpu_percent' => $positive($data['min_cpu_cores'], 100),
            'startup_notes' => $text($data['startup_notes']),
            'query_protocol' => $text($data['query_protocol']),
            'query_port_offset' => (int) ($data['query_port_offset'] ?? 0),
            'mods_enabled' => $data['mods_enabled'] ? 1 : 0,
            'mod_loader' => $text($data['mod_loader']),
            'mod_game_version' => $text($data['mod_game_version']),
        ];
    }

    /** Stores an uploaded cover image (validated by content), or null without a file. */
    private function uploadedImage(Request $request): ?string
    {
        $file = $request->file('image');
        if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        try {
            return $this->images->store($file);
        } catch (RuntimeException $exception) {
            $this->logger->info('Game image rejected', ['reason' => $exception->getMessage()]);

            throw new ValidationException(['image' => [$exception->getMessage()]], Validator::safeInput($request->all()));
        }
    }
}
