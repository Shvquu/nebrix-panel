<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Catalog\ProductRemoval;
use Nebrix\Catalog\ProductUsage;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Website\CatalogCache;
use Psr\Log\LoggerInterface;

/**
 * Deleting a game (Admin → Games → Delete game).
 *
 * A game can be deleted only while nothing refers to it: no service and
 * no order item of the game (any status) and no change of server software
 * to or from one of its variants. Its products can be handled in the same
 * step with the rules of ProductRemoval (never used → deleted, in use →
 * archived); an archived product keeps its game, so the game then stays
 * and is only deactivated. Deleting removes the game, its server software
 * variants (foreign key CASCADE) and its cover image with the image
 * variants. The decision is made again inside a transaction that locks the
 * game row first.
 */
final class GameRemoval
{
    public const DELETED = 'deleted';
    public const DEACTIVATED = 'deactivated';
    /** Inactive already (deactivate) – nothing changed. */
    public const UNCHANGED = 'unchanged';
    /** Delete without handling the products while the game is still referenced. */
    public const REFUSED = 'refused';
    public const MISSING = 'missing';

    public function __construct(
        private readonly Connection $db,
        private readonly ProductUsage $usage,
        private readonly ProductRemoval $products,
        private readonly GameImageStore $images,
        private readonly CatalogCache $catalogCache,
        private readonly LoggerInterface $logger,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Services, orders and software changes of the game and what happens
     * to each of its products (confirmation page).
     *
     * @param array<string, mixed> $game row of nx_games
     * @return array<string, mixed>
     */
    public function report(array $game): array
    {
        $id = (int) $game['id'];
        $references = $this->references($id);
        $serviceStates = [];
        foreach ($this->db->fetchAll('SELECT `status`, COUNT(*) AS `n` FROM `nx_services` WHERE `game_id` = ? GROUP BY `status` ORDER BY `status`', [$id]) as $row) {
            $serviceStates[(string) $row['status']] = (int) $row['n'];
        }
        $plan = $this->usage->plan($this->productIds($id));
        $counts = array_count_values(array_column($plan, 'action')) + ['delete' => 0, 'archive' => 0, 'unchanged' => 0];
        $blocked = $references['services'] > 0 || $references['order_items'] > 0 || $references['software_changes'] > 0;

        return [
            'references' => $references,
            'services_by_status' => $serviceStates,
            'products' => $plan,
            'counts' => $counts,
            // Deletable with its products: nothing refers to the game and every product can be deleted.
            'deletable' => !$blocked && $counts['archive'] === 0 && $counts['unchanged'] === 0,
            'blocked' => $blocked,
            'variants' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_game_variants` WHERE `game_id` = ?', [$id]),
        ];
    }

    /**
     * Deletes or deactivates the game.
     *
     * @param list<int>|null $productIds the game's products confirmed on the confirmation page: these are
     *        deleted (never used) or archived (in use) first; null = leave the products alone. Products of the
     *        game that are not in the list (added after the confirmation) are left unchanged and reported.
     * @param bool $deactivate deactivate instead of deleting
     * @param (callable(array<string, mixed>): void)|null $onProduct called with each ProductRemoval::remove()
     *        outcome right after it (audit log), so a later failure never leaves a product removed unlogged
     * @return array{result: string, game: array<string, mixed>|null, products: list<array<string, mixed>>, skipped: list<array{id: int, name: string}>, references: array{products: int, services: int, order_items: int, software_changes: int}|null}
     */
    public function remove(int $id, ?array $productIds, bool $deactivate, ?callable $onProduct = null): array
    {
        $withProducts = $productIds !== null;
        $products = [];
        $skipped = [];
        if ($withProducts) {
            $confirmed = array_flip(array_map('intval', $productIds));
            foreach ($this->db->fetchAll('SELECT `id`, `name` FROM `nx_products` WHERE `game_id` = ? ORDER BY `id`', [$id]) as $row) {
                if (!isset($confirmed[(int) $row['id']])) {
                    $skipped[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
                    continue;
                }
                // Each product in its own transaction (the product rules lock the product row first).
                $outcome = $this->products->remove((int) $row['id']);
                $products[] = $outcome;
                if ($onProduct !== null) {
                    $onProduct($outcome);
                }
            }
        }

        $outcome = $this->db->transaction(function () use ($id, $withProducts, $deactivate): array {
            // First statement: the row lock (new products, orders and services of the game need it through their foreign keys).
            $game = $this->db->fetchOne('SELECT * FROM `nx_games` WHERE `id` = ? FOR UPDATE', [$id]);
            if ($game === null) {
                return ['result' => self::MISSING, 'game' => null, 'references' => null];
            }
            $references = $this->references($id);
            $referenced = array_sum($references) > 0;
            if (!$deactivate && !$referenced) {
                $this->db->run('DELETE FROM `nx_games` WHERE `id` = ?', [$id]);

                return ['result' => self::DELETED, 'game' => $game, 'references' => $references];
            }
            if (!$deactivate && !$withProducts) {
                return ['result' => self::REFUSED, 'game' => $game, 'references' => $references];
            }
            // Deactivate (asked for, or the game is still in use after its products were handled).
            $changed = $this->db->run('UPDATE `nx_games` SET `is_active` = 0, `updated_at` = ? WHERE `id` = ? AND `is_active` = 1', [$this->clock->nowString(), $id])->rowCount() === 1;

            return ['result' => $changed ? self::DEACTIVATED : self::UNCHANGED, 'game' => $game, 'references' => $references];
        });

        if ($outcome['result'] === self::DELETED) {
            $this->deleteImage($outcome['game']['image'] ?? null);
        }
        if (in_array($outcome['result'], [self::DELETED, self::DEACTIVATED], true) || $products !== []) {
            $this->catalogCache->forget();
        }

        return $outcome + ['products' => $products, 'skipped' => $skipped];
    }

    /**
     * What still refers to the game: its products (also archived ones),
     * services and order items (any status), changes of server software
     * from or to one of its variants.
     *
     * @return array{products: int, services: int, order_items: int, software_changes: int}
     */
    public function references(int $id): array
    {
        return [
            'products' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_products` WHERE `game_id` = ?', [$id]),
            'services' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_services` WHERE `game_id` = ?', [$id]),
            'order_items' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_order_items` WHERE `game_id` = ?', [$id]),
            'software_changes' => (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM `nx_game_software_changes` c WHERE EXISTS (SELECT 1 FROM `nx_game_variants` v WHERE v.`game_id` = ? AND (v.`id` = c.`from_variant_id` OR v.`id` = c.`to_variant_id`))',
                [$id],
            ),
        ];
    }

    /**
     * @return list<int>
     */
    private function productIds(int $id): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $this->db->fetchAll('SELECT `id` FROM `nx_products` WHERE `game_id` = ? ORDER BY `id`', [$id]));
    }

    /**
     * Removes the cover image and its variants unless another game uses the same file.
     */
    private function deleteImage(mixed $image): void
    {
        if (!is_string($image) || $image === '') {
            return;
        }
        if ((int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_games` WHERE `image` = ?', [$image]) > 0) {
            return;
        }
        try {
            $this->images->delete($image);
        } catch (\Throwable $exception) {
            // The game is deleted; a file that cannot be removed only takes space (and is no longer served).
            $this->logger->warning('Cover image of a deleted game could not be removed', ['image' => $image, 'message' => $exception->getMessage()]);
        }
    }
}
