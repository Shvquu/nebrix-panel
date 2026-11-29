<?php

declare(strict_types=1);

namespace Nebrix\Tests\Support;

use Nebrix\Auth\User;
use Nebrix\Service\ServiceRepository;

/**
 * Fixtures of the interface tests (command palette, notifications).
 * Used by FeatureTestCase subclasses.
 */
trait ShellTestHelpers
{
    /**
     * A staff member whose role holds exactly these permissions (plus admin.access).
     *
     * @param list<string> $permissions
     */
    protected function staffWith(array $permissions): User
    {
        $slug = 'shell-' . bin2hex(random_bytes(4));
        $now = $this->clock()->nowString();
        $roleId = $this->db->insert('nx_roles', ['slug' => $slug, 'name' => $slug, 'is_system' => 0, 'is_staff' => 1, 'created_at' => $now, 'updated_at' => $now]);
        foreach (array_unique(['admin.access', ...$permissions]) as $permission) {
            $this->db->insert('nx_role_permissions', ['role_id' => $roleId, 'permission' => $permission]);
        }

        return $this->createUser($slug);
    }

    /** @param array<string, mixed> $config */
    protected function makeService(User $user, string $name, string $category = 'vps', string $status = 'active', array $config = []): int
    {
        return $this->app->container()->get(ServiceRepository::class)->create([
            'user_id' => $user->id, 'category' => $category, 'name' => $name, 'status' => $status,
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR',
            'next_due_at' => '2026-07-01 00:00:00', 'config' => $config,
        ]);
    }

    protected function makeInvoice(User $user, string $number, string $status = 'unpaid', ?int $orderId = null): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_invoices', [
            'number' => $number, 'user_id' => $user->id, 'order_id' => $orderId, 'type' => 'order', 'status' => $status, 'currency' => 'EUR',
            'subtotal' => 1000, 'tax' => 190, 'total' => 1190, 'due_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    protected function makeOrder(User $user, string $number): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_orders', ['number' => $number, 'user_id' => $user->id, 'status' => 'pending', 'currency' => 'EUR', 'subtotal' => 1000, 'tax' => 190, 'total' => 1190, 'created_at' => $now, 'updated_at' => $now]);
    }

    protected function makeTicket(User $user, string $subject): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_tickets', ['user_id' => $user->id, 'subject' => $subject, 'status' => 'open', 'priority' => 'normal', 'created_at' => $now, 'updated_at' => $now]);
    }

    /**
     * An active team membership of $member in $owner's account.
     *
     * @param list<string> $permissions
     * @param list<int> $serviceIds empty = all services
     */
    protected function shareAccount(User $owner, User $member, array $permissions, array $serviceIds = []): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_account_members', [
            'owner_id' => $owner->id, 'member_id' => $member->id, 'email' => $member->email, 'permissions' => implode(',', $permissions),
            'all_services' => $serviceIds === [] ? 1 : 0, 'service_ids' => $serviceIds === [] ? null : implode(',', $serviceIds),
            'status' => 'active', 'invited_by' => $owner->id, 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * Decoded JSON of a palette search.
     *
     * @return array<string, mixed>
     */
    protected function searchJson(string $uri, string $query, array $extra = []): array
    {
        $response = $this->get($uri, ['q' => $query] + $extra);
        self::assertSame(200, $response->status(), $response->body());
        self::assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $data = json_decode($response->body(), true);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * Titles per group key of a palette response.
     *
     * @param array<string, mixed> $data
     * @return array<string, list<string>>
     */
    protected static function titles(array $data): array
    {
        $titles = [];
        foreach ($data['groups'] as $group) {
            $titles[$group['key']] = array_map(static fn (array $item): string => $item['title'], $group['items']);
        }

        return $titles;
    }
}
