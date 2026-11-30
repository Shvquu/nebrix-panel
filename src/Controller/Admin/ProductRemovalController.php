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
     * Bulk deletion, step 1 (GET, from the checkboxes of the product list):
     * every selected product with what will happen to it.
     */
    public function bulkConfirm(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $ids = $this->selectedIds($request, $request->query('ids'));
        if ($ids === null) {
            return $this->redirect('/admin/products');
        }
        $plan = $this->usage->plan($ids);
        if ($plan === []) {
            $this->flash($request, 'error', 'The selected products no longer exist.');

            return $this->redirect('/admin/products');
        }
        $counts = array_count_values(array_column($plan, 'action')) + ['delete' => 0, 'archive' => 0, 'unchanged' => 0];

        return $this->render($request, 'admin/products/bulk.twig', [
            'plan' => $plan,
            'counts' => $counts,
            'categories' => ProductCategory::labels(),
            'result' => null,
        ]);
    }

    /**
     * Bulk deletion, step 2: deletes or archives each product in its own
     * transaction (decided again there), then shows what happened.
     */
    public function bulkRemove(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $ids = $this->selectedIds($request, $request->input('ids'));
        if ($ids === null) {
            return $this->redirect('/admin/products');
        }
        $expected = $request->input('expected');
        $expected = is_array($expected) ? $expected : [];
        $rows = [];
        $deactivated = [];
        foreach ($ids as $id) {
            $outcome = $this->removal->remove($id);
            $this->auditOutcome($request, $outcome);
            if ($outcome['product'] === null) {
                continue;
            }
            $rows[] = [
                'id' => $id, 'name' => (string) $outcome['product']['name'], 'category' => (string) $outcome['product']['category'], 'result' => $outcome['result'],
                // Shown as a delete on the confirmation page, but used in the meantime.
                'changed' => ($expected[(string) $id] ?? null) === 'delete' && $outcome['result'] === ProductRemoval::ARCHIVED,
            ];
            if ($outcome['result'] === ProductRemoval::DELETED) {
                array_push($deactivated, ...$this->deactivations($outcome['cleaned']));
            }
        }
        $counts = array_count_values(array_column($rows, 'result')) + [ProductRemoval::DELETED => 0, ProductRemoval::ARCHIVED => 0, ProductRemoval::UNCHANGED => 0];
        $this->flash($request, 'success', $this->translator->translate(':deleted deleted, :archived archived, :unchanged unchanged.', [
            'deleted' => (string) $counts[ProductRemoval::DELETED], 'archived' => (string) $counts[ProductRemoval::ARCHIVED], 'unchanged' => (string) $counts[ProductRemoval::UNCHANGED],
        ]));
        if ($deactivated !== []) {
            $this->flash($request, 'warning', implode(' ', $deactivated));
        }
        // Post/redirect/get: the result is shown once; reloading it does not repeat the deletion.
        $request->session()->flash('catalog_bulk_result', ['rows' => $rows, 'counts' => $counts]);

        return $this->redirect('/admin/products/bulk/result');
    }

    public function bulkResult(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $result = $request->session()->getFlash('catalog_bulk_result');
        if (!is_array($result)) {
            return $this->redirect('/admin/products');
        }

        return $this->render($request, 'admin/products/bulk.twig', [
            'plan' => [],
            'counts' => [],
            'categories' => ProductCategory::labels(),
            'result' => $result,
        ]);
    }

    /**
     * Product IDs of the bulk selection (1 to MAX_BULK); null with a
     * message when the selection is empty or too large.
     *
     * @return list<int>|null
     */
    private function selectedIds(Request $request, mixed $input): ?array
    {
        $ids = [];
        foreach (is_array($input) ? $input : [] as $value) {
            if (is_string($value) && ctype_digit($value) && strlen($value) <= 10 && (int) $value > 0) {
                $ids[(int) $value] = (int) $value;
            }
        }
        if ($ids === []) {
            $this->flash($request, 'error', 'Select at least one product.');

            return null;
        }
        if (count($ids) > ProductRemoval::MAX_BULK) {
            $this->flash($request, 'error', $this->translator->translate('Select at most :n products at once.', ['n' => (string) ProductRemoval::MAX_BULK]));

            return null;
        }

        return array_values($ids);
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
