<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Billing\Cart\CartService;
use Nebrix\Billing\OrderException;
use Nebrix\Billing\OrderService;
use Nebrix\Catalog\ProductRemoval;
use Nebrix\Repository\ProductRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Writes that started before a product was deleted or archived and finish
 * after it: a cart item is refused with the normal message (no foreign key
 * error), a product form writes nothing and no orphan price history
 * (regression of the catalog review, finding 6).
 */
final class DeletionRaceTest extends FeatureTestCase
{
    use CatalogFixtures;

    public function testACartItemForAProductDeletedOrArchivedMeanwhileIsRefused(): void
    {
        $customer = $this->createUser();
        $orders = $this->app->container()->get(OrderService::class);
        $carts = $this->app->container()->get(CartService::class);
        $removal = $this->app->container()->get(ProductRemoval::class);
        $deleted = $this->product('TS Deleted');
        $archived = $this->product('TS Archived');
        $this->service($this->createUser(), $archived);
        // Checked as orderable (as the cart controller does) …
        $checkedDeleted = $orders->orderable($customer, $deleted);
        $checkedArchived = $orders->orderable($customer, $archived);
        // … then removed before the item is stored.
        self::assertSame(ProductRemoval::DELETED, $removal->remove($deleted)['result']);
        self::assertSame(ProductRemoval::ARCHIVED, $removal->remove($archived)['result']);

        foreach ([$checkedDeleted, $checkedArchived] as $product) {
            try {
                $carts->add($customer->id, $product, ['server_name' => 'Team'], [], 'monthly', []);
                self::fail('A cart item was stored for a product that is no longer in the catalog: ' . $product['name']);
            } catch (OrderException $exception) {
                self::assertSame('This product is not available.', $exception->getMessage());
            }
        }
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_cart_items'));
        // The normal flow still works.
        $other = $this->product('TS Fine');
        $carts->add($customer->id, $orders->orderable($customer, $other), ['server_name' => 'Team'], [], 'monthly', []);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_cart_items WHERE product_id = ?', [$other]));
    }

    public function testAProductFormSavedAfterTheDeletionWritesNoPriceHistory(): void
    {
        $products = $this->app->container()->get(ProductRepository::class);
        $product = $this->product('TS Form', 500, ['billing_cycles' => ['annually' => 1000]]);
        self::assertGreaterThan(0, $this->rows('SELECT COUNT(*) FROM nx_product_price_history WHERE product_id = ?', [$product]));
        self::assertSame(ProductRemoval::DELETED, $this->app->container()->get(ProductRemoval::class)->remove($product)['result']);

        // The form was opened before the deletion and is saved after it.
        self::assertFalse($products->update($product, ['name' => 'TS Form 2', 'price' => 900, 'billing_cycles' => ['annually' => 500]]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_product_price_history WHERE product_id = ?', [$product]), 'No orphan price history.');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$product]));

        // Products that exist are updated as before (with their price history).
        $kept = $this->product('TS Kept');
        self::assertTrue($products->update($kept, ['price' => 700]));
        self::assertSame(700, (int) $this->db->fetchValue('SELECT price FROM nx_product_price_history WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$kept]));
    }
}
