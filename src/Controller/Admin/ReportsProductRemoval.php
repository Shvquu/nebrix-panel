<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Catalog\ProductRemoval;
use Nebrix\Http\Request;
use Nebrix\View\Translator;

/**
 * Audit log entries and messages of ProductRemoval::remove() outcomes,
 * shared by the product deletion (single and bulk) and the game deletion
 * (which deletes or archives the game's products).
 */
trait ReportsProductRemoval
{
    /**
     * Audit log entry of a deletion or archiving (nothing for unchanged or missing products).
     *
     * @param array<string, mixed> $outcome result of ProductRemoval::remove()
     */
    private function auditOutcome(Request $request, array $outcome): void
    {
        $product = $outcome['product'];
        if (!is_array($product)) {
            return;
        }
        if ($outcome['result'] === ProductRemoval::DELETED) {
            $cleaned = $outcome['cleaned'];
            $this->audit($request, 'product.deleted', 'product', (int) $product['id'], [
                'name' => (string) $product['name'], 'slug' => (string) $product['slug'], 'category' => (string) $product['category'],
                'coupons' => array_column($cleaned['coupons'], 'id'), 'sales' => array_column($cleaned['sales'], 'id'),
                'addons' => array_column($cleaned['addons'], 'id'), 'bundles' => array_column($cleaned['bundles'], 'id'),
                'deactivated' => $this->deactivatedIds($cleaned),
                'templates' => $cleaned['templates'], 'cart_items' => $cleaned['cart_items'], 'price_history' => $cleaned['price_history'],
            ]);
        } elseif ($outcome['result'] === ProductRemoval::ARCHIVED) {
            $contracts = $outcome['contracts'];
            $this->audit($request, 'product.archived', 'product', (int) $product['id'], [
                'name' => (string) $product['name'], 'services' => $contracts['services'] ?? 0, 'order_items' => $contracts['order_items'] ?? 0, 'changes' => $contracts['changes'] ?? 0,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $cleaned
     * @return array<string, list<int>>
     */
    private function deactivatedIds(array $cleaned): array
    {
        $ids = [];
        foreach (['coupons', 'sales', 'addons', 'bundles'] as $kind) {
            $list = array_column(array_filter($cleaned[$kind], static fn (array $entry): bool => $entry['emptied']), 'id');
            if ($list !== []) {
                $ids[$kind] = $list;
            }
        }

        return $ids;
    }

    /**
     * Messages about coupons, sales, add-ons and bundles that were left
     * without products by a deletion (and deactivated).
     *
     * @param array<string, mixed> $cleaned
     * @return list<string>
     */
    private function deactivations(array $cleaned): array
    {
        $texts = [
            'coupons' => 'Coupon ":name" applied only to this product. It has been deactivated and now applies to no product – choose new products before you activate it again.',
            'sales' => 'Sale ":name" applied only to this product and has been deactivated.',
            'addons' => 'Add-on ":name" was offered only for this product and has been deactivated.',
            'bundles' => 'Bundle ":name" contained this product and has been deactivated – check its products before you activate it again.',
        ];
        $translator = $this->container->get(Translator::class);
        $messages = [];
        foreach ($texts as $kind => $text) {
            foreach ($cleaned[$kind] as $entry) {
                if ($entry['emptied']) {
                    $messages[] = $translator->translate($text, ['name' => (string) $entry['name']]);
                }
            }
        }

        return $messages;
    }
}
