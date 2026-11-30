<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductRemoval;
use Nebrix\Catalog\ProductUsage;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Repository\ProductRepository;
use Nebrix\View\Translator;

/**
 * Admin → Products → Delete: a confirmation page that shows where the
 * product is used, then the deletion (never used) or archiving (in use) –
 * decided again inside the transaction (ProductRemoval). Archived products
 * can be restored (inactive). Everything needs products.manage and is
 * audit-logged (product.deleted, product.archived, product.restored).
 */
final class ProductRemovalController extends Controller
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly ProductUsage $usage,
        private readonly ProductRemoval $removal,
        private readonly Translator $translator,
    ) {
    }

    public function confirm(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $product = $this->products->find($id) ?? throw HttpException::notFound();

        return $this->render($request, 'admin/products/delete.twig', [
            'product' => $product,
            'archived' => ProductRepository::isArchived($product),
            'usage' => $this->usage->report($product),
            'categories' => ProductCategory::labels(),
        ]);
    }

    public function remove(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $this->products->find($id) ?? throw HttpException::notFound();
        $data = $this->validate($request, ['expected' => 'required|in:delete,archive']);
        $outcome = $this->removal->remove($id);
        $this->auditOutcome($request, $outcome);

        switch ($outcome['result']) {
            case ProductRemoval::DELETED:
                $this->flash($request, 'success', $this->translator->translate('The product ":name" has been deleted.', ['name' => (string) $outcome['product']['name']]));
                $deactivated = $this->deactivations($outcome['cleaned']);
                if ($deactivated !== []) {
                    // One message per type is kept: all deactivations in one warning.
                    $this->flash($request, 'warning', implode(' ', $deactivated));
                }

                return $this->redirect('/admin/products');
            case ProductRemoval::ARCHIVED:
                if ($data['expected'] === 'delete') {
                    // Ordered or otherwise used between the confirmation page and now.
                    $this->flash($request, 'warning', 'The product was used in the meantime (e.g. by a new order), so it has been archived instead of deleted.');
                } else {
                    $this->flash($request, 'success', 'The product has been archived. It can no longer be ordered; existing services, orders and invoices keep it.');
                }

                return $this->redirect('/admin/products/' . $id . '/edit');
            case ProductRemoval::UNCHANGED:
                $this->flash($request, 'info', 'The product is archived already.');

                return $this->redirect('/admin/products/' . $id . '/edit');
            default:
                throw HttpException::notFound();
        }
    }

    public function restore(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $this->products->find($id) ?? throw HttpException::notFound();
        if ($this->removal->restore($id)) {
            $this->audit($request, 'product.restored', 'product', $id);
            $this->flash($request, 'success', 'The product has been restored. It is inactive: activate it in the form when it should be sold again.');
        } else {
            $this->flash($request, 'info', 'The product is not archived.');
        }

        return $this->redirect('/admin/products/' . $id . '/edit');
    }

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
            'coupons' => 'Coupon ":name" applied only to this product. It has been deactivated – without products it would apply to every product, so choose new products before you activate it again.',
            'sales' => 'Sale ":name" applied only to this product and has been deactivated.',
            'addons' => 'Add-on ":name" was offered only for this product and has been deactivated.',
            'bundles' => 'Bundle ":name" has fewer than two products or categories left and has been deactivated.',
        ];
        $messages = [];
        foreach ($texts as $kind => $text) {
            foreach ($cleaned[$kind] as $entry) {
                if ($entry['emptied']) {
                    $messages[] = $this->translator->translate($text, ['name' => (string) $entry['name']]);
                }
            }
        }

        return $messages;
    }
}
