<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Auth\User;
use Nebrix\Billing\OrderService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;

/**
 * Products and everything that can refer to them (services, orders,
 * package changes, coupons, sales, add-ons, bundles, server templates,
 * carts) for the deletion and archive tests.
 */
trait CatalogFixtures
{
    /**
     * A TeamSpeak product (order option: server_name).
     *
     * @param array<string, mixed> $extra
     */
    private function product(string $name, int $price = 500, array $extra = []): int
    {
        return $this->app->container()->get(ProductRepository::class)->create($extra + [
            'category' => 'teamspeak', 'name' => $name, 'slug' => strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $name)) . '-' . random_int(1, 999999), 'price' => $price,
            'setup_fee' => 0, 'currency' => 'EUR', 'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0,
            'provisioning_config' => ['slots' => 32],
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function service(User $owner, int $productId, string $status = Service::STATUS_ACTIVE, array $extra = []): int
    {
        return $this->app->container()->get(ServiceRepository::class)->create($extra + [
            'user_id' => $owner->id, 'product_id' => $productId, 'category' => 'teamspeak', 'name' => 'Team ' . $productId, 'status' => $status, 'billing_cycle' => 'monthly',
            'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => $this->clock()->now()->modify('+20 days')->format('Y-m-d H:i:s'),
            'config' => ['slots' => 32],
        ]);
    }

    /**
     * Places an order for the product (as the customer would).
     *
     * @return array{order_id: int, invoice_id: int}
     */
    private function order(User $customer, int $productId): array
    {
        $placed = $this->app->container()->get(OrderService::class)->place($customer, $productId, ['server_name' => 'Team'], '127.0.0.1');

        return ['order_id' => (int) $placed['order_id'], 'invoice_id' => (int) $placed['invoice_id']];
    }

    private function serviceChange(User $owner, int $serviceId, ?int $from, int $to, string $status = 'completed'): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_service_changes', [
            'service_id' => $serviceId, 'user_id' => $owner->id, 'from_product_id' => $from, 'to_product_id' => $to, 'direction' => 'upgrade', 'status' => $status,
            'old_recurring' => 500, 'new_recurring' => 900, 'charge' => 0, 'currency' => 'EUR', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * @param list<int> $productIds
     */
    private function coupon(string $code, array $productIds, bool $active = true): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_coupons', [
            'code' => $code, 'type' => 'percent', 'value' => 1000, 'duration' => 'once', 'product_ids' => $productIds !== [] ? implode(',', $productIds) : null,
            'max_uses_per_customer' => 1, 'is_active' => $active ? 1 : 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * @param list<int> $productIds
     */
    private function sale(string $name, array $productIds): int
    {
        $now = $this->clock()->now();

        return $this->db->insert('nx_sales', [
            'name' => $name, 'discount_bp' => 2000, 'permanent' => 1, 'scope' => 'products', 'product_ids' => implode(',', $productIds),
            'starts_at' => $now->modify('-1 day')->format('Y-m-d H:i:s'), 'ends_at' => $now->modify('+10 days')->format('Y-m-d H:i:s'), 'show_banner' => 0, 'is_active' => 1,
            'created_at' => $now->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param list<int> $productIds
     */
    private function addon(string $name, array $productIds, string $categories = ''): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_addons', [
            'name' => $name, 'kind' => 'custom', 'price' => 100, 'currency' => 'EUR', 'tax_rate_bp' => 1900, 'max_quantity' => 1,
            'product_ids' => $productIds !== [] ? implode(',', $productIds) : null, 'categories' => $categories !== '' ? $categories : null, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * @param list<array{product_id?: int, category?: string}> $components
     */
    private function bundle(string $name, array $components): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_bundles', [
            'name' => $name, 'components' => (string) json_encode($components), 'discount_type' => 'percent', 'discount_value' => 1000, 'permanent' => 1, 'is_active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * A server template offered for the products (on a Proxmox integration).
     *
     * @param list<int> $productIds
     */
    private function template(string $name, array $productIds): int
    {
        $now = $this->clock()->nowString();
        $integration = $this->db->insert('nx_integrations', ['type' => 'proxmox', 'name' => 'PVE ' . $name, 'is_enabled' => 1, 'config' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        $id = $this->db->insert('nx_server_templates', ['integration_id' => $integration, 'name' => $name, 'type' => 'lxc', 'source' => 'local:vztmpl/debian-12.tar.zst', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($productIds as $productId) {
            $this->db->insert('nx_server_template_products', ['template_id' => $id, 'product_id' => $productId]);
        }

        return $id;
    }

    private function cartItem(User $customer, int $productId): int
    {
        $now = $this->clock()->nowString();
        $cart = $this->db->fetchValue('SELECT id FROM nx_carts WHERE user_id = ?', [$customer->id]) ?? $this->db->insert('nx_carts', ['user_id' => $customer->id, 'created_at' => $now, 'updated_at' => $now]);

        return $this->db->insert('nx_cart_items', ['cart_id' => (int) $cart, 'product_id' => $productId, 'billing_cycle' => 'monthly', 'options' => '{"server_name":"Team"}', 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @param list<mixed> $params */
    private function rows(string $sql, array $params = []): int
    {
        return (int) $this->db->fetchValue($sql, $params);
    }
}
