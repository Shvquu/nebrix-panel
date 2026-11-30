<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Catalog\ProductRemoval;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRemoval;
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
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Game catalog (Admin → Games): the games customers choose before they
 * order a game server, with texts, cover image and the Pterodactyl mapping.
 * Viewing needs products.view, changes products.manage (re-checked here);
 * every change is audit-logged. A game is deleted only after a confirmation
 * page and while no service, order or software change refers to it; its
 * products can be deleted (never used) or archived (in use) in the same
 * step – otherwise it is deactivated instead (GameRemoval).
 */
final class GameController extends Controller
{
    use ReportsProductRemoval;

    public function __construct(
        private readonly GameRepository $games,
        private readonly GameImageStore $images,
        private readonly LoggerInterface $logger,
        private readonly GameVariantRepository $variants,
        private readonly GameVariantService $variantService,
        private readonly GameRemoval $removal,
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

    /**
     * Confirmation page of "Delete game": what refers to the game and what
     * happens to each of its products.
     */
    public function confirmDelete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $game = $this->games->find($id) ?? throw HttpException::notFound();

        return $this->render($request, 'admin/games/delete.twig', [
            'game' => $game,
            'report' => $this->removal->report($game),
            'categories' => \Nebrix\Catalog\ProductCategory::labels(),
        ]);
    }

    /**
     * Deletes the game (mode=delete, the default) or deactivates it
     * (mode=deactivate); products=1 first deletes the unused and archives
     * the used products confirmed on the confirmation page (product_ids[]).
     * A game that is still referenced is deactivated when its products were
     * handled, else the deletion is refused.
     */
    public function delete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $this->games->find($id) ?? throw HttpException::notFound();
        $deactivate = $request->string('mode') === 'deactivate';
        $confirmed = null;
        if ($request->string('products') === '1') {
            $confirmed = [];
            foreach ((array) $request->input('product_ids', []) as $value) {
                if (is_string($value) && ctype_digit($value) && strlen($value) <= 10) {
                    $confirmed[] = (int) $value;
                }
            }
        }

        $deleted = 0;
        $archived = 0;
        $deactivations = [];
        // Each product is audit-logged right after its deletion or archiving.
        $outcome = $this->removal->remove($id, $confirmed, $deactivate, function (array $product) use ($request, &$deleted, &$archived, &$deactivations): void {
            $this->auditOutcome($request, $product);
            $deleted += $product['result'] === ProductRemoval::DELETED ? 1 : 0;
            $archived += $product['result'] === ProductRemoval::ARCHIVED ? 1 : 0;
            if ($product['result'] === ProductRemoval::DELETED) {
                array_push($deactivations, ...$this->deactivations($product['cleaned']));
            }
        });
        $translator = $this->container->get(\Nebrix\View\Translator::class);
        $summary = $outcome['products'] !== [] ? ' ' . $translator->translate('Products: :deleted deleted, :archived archived.', ['deleted' => (string) $deleted, 'archived' => (string) $archived]) : '';
        if ($outcome['skipped'] !== []) {
            // Added to the game after the confirmation page: not touched.
            $summary .= ' ' . $translator->translate('Left unchanged (added after the confirmation): :names.', ['names' => implode(', ', array_column($outcome['skipped'], 'name'))]);
        }
        // Coupons, sales, add-ons and bundles left without products (one message per type is kept).
        $warnings = $deactivations !== [] ? ' ' . implode(' ', $deactivations) : '';
        $game = $outcome['game'];
        if ($game === null) {
            // Deleted by someone else in the meantime (products handled here are audit-logged already).
            $this->flash($request, 'error', 'The game no longer exists.');

            return $this->redirect('/admin/games');
        }

        switch ($outcome['result']) {
            case GameRemoval::DELETED:
                $this->audit($request, 'game.deleted', 'game', $id, ['slug' => $game['slug'], 'name' => $game['name'], 'products_deleted' => $deleted]);
                $this->flash($request, 'success', $translator->translate('The game ":name" has been deleted.', ['name' => (string) $game['name']]) . $summary);
                if ($warnings !== '') {
                    $this->flash($request, 'warning', trim($warnings));
                }

                return $this->redirect('/admin/games');
            case GameRemoval::DEACTIVATED:
            case GameRemoval::UNCHANGED:
                if ($outcome['result'] === GameRemoval::DEACTIVATED) {
                    $this->audit($request, 'game.deactivated', 'game', $id, ['slug' => $game['slug'], 'products_deleted' => $deleted, 'products_archived' => $archived] + ($outcome['references'] ?? []));
                }
                if ($deactivate) {
                    $this->flash($request, 'success', $translator->translate('The game has been deactivated. Its services keep running; it is no longer offered.') . $summary);
                    if ($warnings !== '') {
                        $this->flash($request, 'warning', trim($warnings));
                    }
                } else {
                    $this->flash($request, 'warning', $translator->translate('The game is still in use (services, orders or archived products), so it has been deactivated instead of deleted.') . $summary . $warnings);
                }

                return $this->redirect('/admin/games/' . $id);
            default:
                $this->flash($request, 'error', 'Products, services or orders use this game. Delete it together with its products, or deactivate it.');

                return $this->redirect('/admin/games/' . $id . '/delete');
        }
    }

    /**
     * @param array<string, mixed>|null $game
     */
    private function form(Request $request, ?array $game): Response
    {
        return $this->render($request, 'admin/games/form.twig', [
            'game' => $game,
            'software' => $game !== null ? $this->software($request, (int) $game['id']) : null,
            'below_minimum' => $game !== null ? $this->games->productsBelowMinimum($game) : [],
            'products' => $game !== null ? $this->container->get(\Nebrix\Database\Connection::class)->fetchAll(
                'SELECT `id`, `name`, `is_active`, `is_visible`, `archived_at` FROM `nx_products` WHERE `game_id` = ? ORDER BY `archived_at` IS NOT NULL, `sort_order`, `price` LIMIT 200',
                [(int) $game['id']],
            ) : [],
        ]);
    }

    /**
     * Section "Server software" of the game page: the stored variants and –
     * after "Load from Pterodactyl" (?software=load&software_integration=…, products.manage) – the
     * eggs of the chosen panel (1.x: of the chosen nest; 2.x: filtered by
     * the search text). Errors of the panel are logged and shown generically.
     *
     * @return array<string, mixed>
     */
    private function software(Request $request, int $gameId): array
    {
        $panels = $this->variantService->panels();
        $stored = $this->variants->forGame($gameId);
        $input = [
            'integration_id' => ctype_digit($request->string('software_integration')) ? (int) $request->string('software_integration') : (int) (array_key_first($panels) ?? 0),
            'nest_id' => ctype_digit($request->string('software_nest')) && (int) $request->string('software_nest') > 0 ? (int) $request->string('software_nest') : null,
            'search' => mb_substr(trim($request->string('software_search')), 0, 60),
        ];
        $loaded = null;
        $nests = null;
        $generation = null;
        $error = null;
        if ($request->query('software') === 'load' && $this->can($request, Permission::PRODUCTS_MANAGE)) {
            $integration = $this->variantService->panel($input['integration_id']);
            if ($integration === null) {
                $error = 'Choose an active Pterodactyl integration.';
            } else {
                try {
                    $generation = $this->variantService->generation($integration);
                    if ($generation === 1) {
                        $nests = $this->variantService->nests($integration);
                    }
                    if ($generation === 2 || $input['nest_id'] !== null) {
                        $loaded = $this->variantService->eggs($integration, $input['nest_id'], $input['search']);
                    }
                } catch (IntegrationException $exception) {
                    $this->logger->warning('Pterodactyl eggs could not be loaded', ['game' => $gameId, 'integration' => $integration->id, 'message' => $exception->getMessage()]);
                    $error = 'Pterodactyl could not be reached or answered with an error. Details are in the log.';
                }
            }
        }

        // One row per egg: the loaded ones (with their stored variant) first, then the other stored variants.
        $rows = [];
        $byKey = [];
        foreach ($stored as $variant) {
            $byKey[(int) $variant['integration_id'] . '-' . (int) $variant['egg_id']] = $variant;
        }
        foreach ($loaded ?? [] as $egg) {
            $key = $input['integration_id'] . '-' . $egg['id'];
            $variant = $byKey[$key] ?? null;
            unset($byKey[$key]);
            $rows[] = [
                'key' => $key, 'variant' => $variant, 'egg_id' => $egg['id'], 'nest_id' => $egg['nest_id'], 'egg_name' => $egg['name'], 'egg_description' => $egg['description'],
                'images' => $egg['docker_images'], 'integration' => $panels[$input['integration_id']] ?? '', 'available' => true, 'loaded' => true,
                'startup' => $egg['startup'], 'variables' => count($egg['variables']),
            ];
        }
        foreach ($byKey as $key => $variant) {
            $rows[] = [
                'key' => $key, 'variant' => $variant, 'egg_id' => (int) $variant['egg_id'], 'nest_id' => $variant['nest_id'] !== null ? (int) $variant['nest_id'] : null,
                'egg_name' => (string) ($variant['egg_name'] ?? ''), 'egg_description' => (string) ($variant['egg_description'] ?? ''), 'images' => GameVariantRepository::images($variant),
                'integration' => (string) ($variant['integration_name'] ?? ''), 'available' => (int) $variant['available'] === 1, 'loaded' => false, 'startup' => null, 'variables' => null,
            ];
        }

        return [
            'panels' => $panels,
            'variants' => $stored,
            'rows' => $rows,
            'loaded' => $loaded !== null,
            'nests' => $nests,
            'generation' => $generation,
            'error' => $error,
            'input' => $input,
            'loaders' => GameVariantRepository::MOD_LOADERS,
        ];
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
            'mod_loader' => 'nullable|in:' . implode(',', array_keys(\Nebrix\Live\Mods\ModInstaller::LOADERS)),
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
