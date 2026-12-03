<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use Nebrix\Dashboard\ServiceCategories;
use Nebrix\Repository\CustomerGroupRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Service category tiles of the dashboard: real counts of active products
 * (own and shared), order links only for orderable categories, tiles
 * without products or offers left out, empty state when nothing remains.
 */
final class ServiceCategoriesTest extends FeatureTestCase
{
    use DashboardHelpers;

    private function product(string $category, ?int $groupId = null): void
    {
        $this->app->container()->get(ProductRepository::class)->create([
            'category' => $category, 'name' => ucfirst($category) . ' ' . bin2hex(random_bytes(2)), 'slug' => $category . '-' . bin2hex(random_bytes(3)), 'price' => 500, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => [], 'customer_group_id' => $groupId,
        ]);
    }

    /** @return array<string, string> tile key => rendered tile */
    private function tiles(string $body): array
    {
        preg_match_all('#<li class="ui-card dash-category[^"]*" data-category="([a-z]+)">(.*?)</li>#s', $body, $matches, PREG_SET_ORDER);
        $tiles = [];
        foreach ($matches as $m) {
            $tiles[$m[1]] = $m[2];
        }

        return $tiles;
    }

    public function testTilesCountActiveProductsAndLinkToTheFilteredList(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        $this->service($member, ['category' => 'vps', 'name' => 'VPS M']);
        $this->service($member, ['category' => 'lxc', 'name' => 'Container']);
        $this->service($member, ['category' => 'lxc', 'name' => 'Suspended', 'status' => 'suspended']);
        $this->service($member, ['category' => 'dedicated', 'name' => 'Old', 'status' => 'terminated']);
        $this->service($member, ['category' => 'nextcloud', 'name' => 'Cloud']);
        $shared = $this->service($owner, ['category' => 'minecraft', 'name' => 'Shared game']);
        $this->member($owner, $member, ['services.view'], [$shared]);
        $this->product('domain');
        $this->product('lxc');
        $this->actingAs($member);

        $body = $this->get('/dashboard')->body();
        $tiles = $this->tiles($body);
        self::assertSame(['vps', 'gameserver', 'domain', 'more'], array_keys($tiles), 'Tiles with products or offers, in the fixed order; dedicated, webhosting and TeamSpeak are left out.');
        self::assertStringContainsString('2 active products', $tiles['vps'], 'VPS and LXC share a tile; suspended servers are not active.');
        self::assertStringContainsString('href="/services?category=vps"', $tiles['vps']);
        self::assertStringContainsString('href="/store?category=lxc"', $tiles['vps'], 'Order link of the orderable category.');
        self::assertStringContainsString('1 active product', $tiles['gameserver'], 'Shared services count.');
        self::assertStringNotContainsString('/store', $tiles['gameserver'], 'Nothing to order in this category.');
        self::assertStringContainsString('No products yet', $tiles['domain']);
        self::assertStringContainsString('href="/store?category=domain"', $tiles['domain']);
        self::assertStringContainsString('Additional services', $tiles['more']);
        self::assertStringContainsString('data-widget="categories"', $body);
        self::assertNoInlineCode($body);
    }

    public function testEmptyStateAndGroupsThatMayNotOrder(): void
    {
        $groups = $this->app->container()->get(CustomerGroupRepository::class);
        $blocked = $groups->save(null, ['name' => 'Blocked', 'description' => null, 'discount_bp' => 0, 'can_order' => false, 'can_manage_services' => true]);
        $this->product('vps');
        $user = $this->createUser(attributes: ['customer_group_id' => $blocked]);
        $this->actingAs($user);

        $body = $this->get('/dashboard')->body();
        self::assertSame([], $this->tiles($body), 'May not order and has no services.');
        self::assertStringContainsString('No service categories are available for your account.', $body, 'Intentional empty state.');

        $this->service($user, ['category' => 'teamspeak', 'name' => 'TS']);
        $tiles = $this->tiles($this->get('/dashboard')->body());
        self::assertSame(['teamspeak'], array_keys($tiles));
        self::assertStringNotContainsString('/store', $tiles['teamspeak'], 'No order link for groups that may not order.');
    }

    public function testCategoryKeys(): void
    {
        self::assertSame('vps', ServiceCategories::keyOf('lxc'));
        self::assertSame('gameserver', ServiceCategories::keyOf('minecraft'));
        self::assertSame('more', ServiceCategories::keyOf('nextcloud'));
        self::assertSame('more', ServiceCategories::keyOf('something-new'));
        self::assertTrue(ServiceCategories::exists('dedicated'));
        self::assertFalse(ServiceCategories::exists('lxc'));
    }
}
