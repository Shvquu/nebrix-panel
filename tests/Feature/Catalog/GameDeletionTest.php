<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Auth\Role;
use Nebrix\Cache\CacheStore;
use Nebrix\Core\Config;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Service\Service;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\MarketingTestHelpers;
use Nebrix\Tests\Support\TemporaryFiles;
use Nebrix\Website\CatalogCache;

/**
 * Admin → Games → Delete game: the confirmation page, deleting an unused
 * game with its products, server software and cover image (with its image
 * variants), deactivating a game that is in use (services, order items,
 * software changes) while its unused products are deleted and its used
 * ones archived, an order in between, permissions, CSRF and the website.
 */
final class GameDeletionTest extends FeatureTestCase
{
    use CatalogFixtures;
    use MarketingTestHelpers;

    private string $imageDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/nebrix-game-delete-' . bin2hex(random_bytes(4));
        $dir = $this->imageDir;
        $this->app->container()->set(GameImageStore::class, static fn ($c): GameImageStore => new GameImageStore($c->get(Config::class), $dir, false));
    }

    protected function tearDown(): void
    {
        TemporaryFiles::remove($this->imageDir);
        parent::tearDown();
    }

    /**
     * A game with a cover image (and an image variant file) and one server software variant.
     *
     * @return array{id: int, image: string}
     */
    private function gameWithCover(string $name, string $slug): array
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->postFile('/admin/games', 'image', $this->cover(), [
            'name' => $name, 'slug' => $slug, 'short_description' => $name . ' servers', 'sort_order' => '0', 'is_active' => '1', 'egg_id' => '5', 'min_memory_gb' => '', 'min_disk_gb' => '', 'min_cpu_cores' => '',
        ]);
        $game = $this->db->fetchOne('SELECT id, image FROM nx_games WHERE slug = ?', [$slug]) ?? throw new \RuntimeException('Game not created.');
        $image = (string) $game['image'];
        self::assertFileExists($this->imageDir . '/' . $image);
        // A responsive variant of the cover (as the scheduler creates them).
        @mkdir($this->imageDir . '/variants', 0775, true);
        file_put_contents($this->imageDir . '/variants/' . substr($image, 0, 32) . '.480.0123456789.webp', 'webp');
        $now = $this->clock()->nowString();
        $this->db->insert('nx_game_variants', ['game_id' => (int) $game['id'], 'egg_id' => 5, 'name' => 'Vanilla', 'is_default' => 1, 'created_at' => $now, 'updated_at' => $now]);

        return ['id' => (int) $game['id'], 'image' => $image];
    }

    /** A small PNG cover, 64×36 px (wide enough for responsive variants where GD is available). */
    private function cover(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAEAAAAAkCAIAAAC2bqvFAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAPElEQVRYw+3PAQkAMAgAMH0aIxrRWG8hCFuDZfXEZS+OExAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQENj2ARXaAbAVgBlwAAAAAElFTkSuQmCC', true);
    }

    /**
     * The form of the confirmation page that handles the products (with the product IDs it shows).
     *
     * @return array<string, mixed>
     */
    private function confirmed(int $game, string $mode = 'delete'): array
    {
        $html = $this->get('/admin/games/' . $game . '/delete')->body();
        preg_match_all('#name="product_ids\[\]" value="(\d+)"#', $html, $ids);

        return ['mode' => $mode, 'products' => '1', 'product_ids' => array_values(array_unique($ids[1]))];
    }

    private function gameProduct(string $name, int $game): int
    {
        return $this->product($name, 500, ['category' => 'minecraft', 'game_id' => $game, 'provisioning_config' => ['memory_mb' => 4096, 'disk_mb' => 10240, 'cpu_percent' => 100]]);
    }

    public function testAnUnusedGameIsDeletedWithItsProductsServerSoftwareAndCover(): void
    {
        ['id' => $game, 'image' => $image] = $this->gameWithCover('Rust', 'rust');
        $basic = $this->gameProduct('Rust Basic', $game);
        $pro = $this->gameProduct('Rust Pro', $game);
        $other = $this->product('TS Voice');
        $coupon = $this->coupon('RUST', [$basic, $pro]);
        $shared = $this->coupon('MIXED', [$basic, $other]);

        $page = $this->get('/admin/games/' . $game . '/delete');
        self::assertSame(200, $page->status());
        $html = $page->body();
        self::assertStringContainsString('This game was never ordered. It can be deleted.', $html);
        self::assertSame(2, substr_count($html, 'will be deleted'));
        self::assertStringContainsString('Delete the game and 2 products', $html);

        $response = $this->post('/admin/games/' . $game . '/delete', $this->confirmed($game));
        $this->assertRedirect($response, '/admin/games');
        $list = $this->followRedirect($response)->body();
        self::assertStringContainsString('The game &quot;Rust&quot; has been deleted. Products: 2 deleted, 0 archived.', $list);
        self::assertStringContainsString('Coupon &quot;RUST&quot; applied only to this product', $list);

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_games WHERE id = ?', [$game]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_game_variants WHERE game_id = ?', [$game]), 'The server software goes with the game.');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id IN (?, ?)', [$basic, $pro]));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$other]));
        self::assertSame(['product_ids' => \Nebrix\Billing\Coupons\CouponService::NO_PRODUCTS, 'is_active' => 0], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$coupon]));
        self::assertSame(['product_ids' => (string) $other, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$shared]));
        self::assertFileDoesNotExist($this->imageDir . '/' . $image);
        self::assertSame([], array_map('basename', glob($this->imageDir . '/variants/' . substr($image, 0, 32) . '.*') ?: []), 'The image variants are removed too.');
        $audit = $this->db->fetchOne("SELECT details FROM nx_audit_log WHERE action = 'game.deleted' AND target_id = ?", [$game]);
        self::assertNotNull($audit);
        self::assertSame(['slug' => 'rust', 'name' => 'Rust', 'products_deleted' => 2], json_decode((string) $audit['details'], true));
        self::assertSame(2, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.deleted'"));
    }

    public function testAGameInUseIsDeactivatedWhileItsProductsAreDeletedOrArchived(): void
    {
        ['id' => $game, 'image' => $image] = $this->gameWithCover('Valheim', 'valheim');
        $used = $this->gameProduct('Valheim 8 GB', $game);
        $unused = $this->gameProduct('Valheim 4 GB', $game);
        $this->coupon('VALHEIM4', [$unused]);
        $owner = $this->createUser();
        $this->service($owner, $used, Service::STATUS_ACTIVE, ['category' => 'minecraft', 'game_id' => $game, 'game_name' => 'Valheim']);

        $html = $this->get('/admin/games/' . $game . '/delete')->body();
        self::assertStringContainsString('This game is in use and can only be deactivated.', $html);
        self::assertStringContainsString('1 service', $html);
        self::assertMatchesRegularExpression('#Valheim 8 GB.*?will be archived#s', $html);
        self::assertMatchesRegularExpression('#Valheim 4 GB.*?will be deleted#s', $html);
        self::assertStringContainsString('Deactivate the game, delete 1 and archive 1 products', $html);
        self::assertStringContainsString('Only deactivate the game', $html);
        self::assertStringNotContainsString('Delete the game and', $html);

        // Without handling the products, a deletion is refused (nothing changes).
        $this->assertRedirect($this->post('/admin/games/' . $game . '/delete', ['mode' => 'delete']), '/admin/games/' . $game . '/delete');
        self::assertSame(['is_active' => 1], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM nx_products WHERE game_id = ?', [$game]));

        // Even a request for the deletion only deactivates the game once the products are handled.
        $response = $this->post('/admin/games/' . $game . '/delete', $this->confirmed($game));
        $this->assertRedirect($response, '/admin/games/' . $game);
        $page = $this->followRedirect($response)->body();
        self::assertStringContainsString('so it has been deactivated instead of deleted. Products: 1 deleted, 1 archived. Coupon &quot;VALHEIM4&quot; applied only to this product', $page);
        self::assertSame(['is_active' => 0], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]));
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$used]));
        self::assertSame($game, (int) $this->db->fetchValue('SELECT game_id FROM nx_products WHERE id = ?', [$used]), 'The archived product keeps its game.');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$unused]));
        self::assertSame($game, (int) $this->db->fetchValue('SELECT game_id FROM nx_services WHERE product_id = ?', [$used]));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_game_variants WHERE game_id = ?', [$game]), 'The service keeps its server software.');
        self::assertFileExists($this->imageDir . '/' . $image);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.deactivated' AND target_id = ?", [$game]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.deleted'"));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.archived' AND target_id = ?", [$used]));
    }

    public function testOrderItemsAndSoftwareChangesAloneKeepTheGame(): void
    {
        // Order items of the game whose product moved to no game.
        ['id' => $ordered] = $this->gameWithCover('ARK', 'ark');
        $product = $this->gameProduct('ARK 16 GB', $ordered);
        $this->order($this->createUser(), $product);
        $this->db->update('nx_products', ['game_id' => null], ['id' => $product]);
        // A software change to a variant of the game (of a service without the game).
        ['id' => $changed] = $this->gameWithCover('Palworld', 'palworld');
        $variant = (int) $this->db->fetchValue('SELECT id FROM nx_game_variants WHERE game_id = ?', [$changed]);
        $owner = $this->createUser();
        $service = $this->service($owner, $this->product('TS Other'));
        $now = $this->clock()->nowString();
        $this->db->insert('nx_game_software_changes', ['service_id' => $service, 'to_variant_id' => $variant, 'to_name' => 'Vanilla', 'status' => 'done', 'created_at' => $now, 'updated_at' => $now]);

        foreach ([$ordered => '1 order item', $changed => '1 software change'] as $game => $reason) {
            $html = $this->get('/admin/games/' . $game . '/delete')->body();
            self::assertStringContainsString('This game is in use and can only be deactivated.', $html, $reason);
            self::assertStringContainsString($reason, $html);
            $this->post('/admin/games/' . $game . '/delete', $this->confirmed($game));
            self::assertSame(['is_active' => 0], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]), $reason);
        }
        self::assertSame($ordered, (int) $this->db->fetchValue('SELECT game_id FROM nx_order_items WHERE product_id = ?', [$product]));
        self::assertSame($variant, (int) $this->db->fetchValue('SELECT to_variant_id FROM nx_game_software_changes WHERE service_id = ?', [$service]));
    }

    public function testAnOrderAfterTheConfirmationKeepsTheGameAndArchivesTheProduct(): void
    {
        ['id' => $game] = $this->gameWithCover('Satisfactory', 'satisfactory');
        $product = $this->gameProduct('Satisfactory 12 GB', $game);
        self::assertStringContainsString('Delete the game and 1 product<', $this->get('/admin/games/' . $game . '/delete')->body());

        $this->order($this->createUser(), $product);

        $this->assertRedirect($this->post('/admin/games/' . $game . '/delete', $this->confirmed($game)), '/admin/games/' . $game);
        self::assertSame(['is_active' => 0], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]));
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$product]));
    }

    public function testOnlyDeactivatingLeavesTheProductsAlone(): void
    {
        ['id' => $game] = $this->gameWithCover('Rust', 'rust');
        $product = $this->gameProduct('Rust Basic', $game);
        $this->service($this->createUser(), $product, Service::STATUS_ACTIVE, ['game_id' => $game]);
        $this->assertRedirect($this->post('/admin/games/' . $game . '/delete', ['mode' => 'deactivate']), '/admin/games/' . $game);
        self::assertSame(['is_active' => 0], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]));
        self::assertSame(['archived_at' => null, 'is_active' => 1], $this->db->fetchOne('SELECT archived_at, is_active FROM nx_products WHERE id = ?', [$product]));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.deactivated' AND target_id = ?", [$game]));
        // Inactive already: no second entry, and the page no longer offers "only deactivate".
        $this->post('/admin/games/' . $game . '/delete', ['mode' => 'deactivate']);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.deactivated' AND target_id = ?", [$game]));
        self::assertStringNotContainsString('Only deactivate the game', $this->get('/admin/games/' . $game . '/delete')->body());
    }

    public function testTheWebsiteDropsADeletedGameAtOnce(): void
    {
        $games = $this->app->container()->get(GameRepository::class);
        $game = $games->save(null, ['name' => 'Valheim', 'slug' => 'valheim', 'is_active' => 1, 'sort_order' => 0, 'egg_id' => 5]);
        $this->gameProduct('Valheim 4 GB', $game);
        self::assertSame(200, $this->get('/products/gameserver/valheim')->status());
        self::assertNotNull($this->app->container()->get(CacheStore::class)->get(CatalogCache::KEY));

        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/games/' . $game . '/delete', $this->confirmed($game));
        self::assertNull($this->app->container()->get(CacheStore::class)->get(CatalogCache::KEY), 'The cached catalog is dropped.');
        $this->cookies = [];
        self::assertSame(404, $this->get('/products/gameserver/valheim')->status());
        self::assertStringNotContainsString('Valheim', $this->get('/products/gameserver')->body());
    }

    public function testProductsAddedAfterTheConfirmationAreLeftUnchanged(): void
    {
        ['id' => $game, 'image' => $image] = $this->gameWithCover('Rust', 'rust');
        $shown = $this->gameProduct('Rust Basic', $game);
        $form = $this->confirmed($game);
        self::assertSame([(string) $shown], $form['product_ids']);

        // Another admin adds a package while the confirmation page is open.
        $added = $this->gameProduct('Rust Late', $game);

        $response = $this->post('/admin/games/' . $game . '/delete', $form);
        $this->assertRedirect($response, '/admin/games/' . $game);
        self::assertStringContainsString('Left unchanged (added after the confirmation): Rust Late.', $this->followRedirect($response)->body());
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$shown]));
        self::assertSame(['game_id' => $game, 'archived_at' => null, 'is_active' => 1], $this->db->fetchOne('SELECT game_id, archived_at, is_active FROM nx_products WHERE id = ?', [$added]));
        self::assertSame(['is_active' => 0], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]), 'Still referenced: deactivated, not deleted.');
        self::assertFileExists($this->imageDir . '/' . $image);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.deleted' AND target_id = ?", [$shown]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE target_id = ? AND action LIKE 'product.%'", [$added]));
    }

    public function testEachProductIsReportedRightAfterItsRemoval(): void
    {
        $games = $this->app->container()->get(GameRepository::class);
        $game = $games->save(null, ['name' => 'ARK', 'slug' => 'ark', 'is_active' => 1, 'sort_order' => 0]);
        $first = $this->gameProduct('ARK S', $game);
        $second = $this->gameProduct('ARK L', $game);
        $reported = [];
        // The game disappears after the first product (another admin): both products are still reported.
        $outcome = $this->app->container()->get(\Nebrix\Game\GameRemoval::class)->remove($game, [$first, $second], false, function (array $product) use (&$reported, $game): void {
            $reported[] = [(int) $product['product']['id'], $product['result']];
            $this->db->run('DELETE FROM nx_games WHERE id = ?', [$game]);
        });
        self::assertSame(\Nebrix\Game\GameRemoval::MISSING, $outcome['result']);
        self::assertSame([[$first, 'deleted'], [$second, 'deleted']], $reported);
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id IN (?, ?)', [$first, $second]));
    }

    public function testOnlyStaffWithProductsManageDeleteGames(): void
    {
        $game = $this->app->container()->get(GameRepository::class)->save(null, ['name' => 'Rust', 'slug' => 'rust', 'is_active' => 1, 'sort_order' => 0]);
        $this->actingAs($this->staffWith(['products.view']));
        self::assertSame(403, $this->get('/admin/games/' . $game . '/delete')->status());
        self::assertSame(403, $this->post('/admin/games/' . $game . '/delete', ['mode' => 'delete'])->status());
        self::assertSame(403, $this->post('/admin/games/' . $game . '/delete', ['mode' => 'deactivate'])->status());
        self::assertStringNotContainsString('/admin/games/' . $game . '/delete', $this->get('/admin/games/' . $game)->body());

        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/games/' . $game . '/delete')->status());
        self::assertNotSame(302, $this->post('/admin/games/' . $game . '/delete', ['mode' => 'delete'])->status());

        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertSame(419, $this->post('/admin/games/' . $game . '/delete', ['mode' => 'delete'], false)->status());
        self::assertSame(404, $this->get('/admin/games/999999/delete')->status());
        self::assertSame(404, $this->post('/admin/games/999999/delete', ['mode' => 'delete'])->status());
        self::assertSame(['is_active' => 1], $this->db->fetchOne('SELECT is_active FROM nx_games WHERE id = ?', [$game]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action LIKE 'game.%'"));
    }
}
