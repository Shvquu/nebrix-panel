<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use Nebrix\Auth\User;
use Nebrix\Service\ServiceRepository;

/**
 * Shared fixtures of the dashboard tests (services, team memberships).
 */
trait DashboardHelpers
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $remote
     */
    private function service(User $owner, array $data = [], array $remote = []): int
    {
        $services = $this->app->container()->get(ServiceRepository::class);
        $id = $services->create($data + [
            'user_id' => $owner->id, 'category' => 'vps', 'name' => 'VPS M', 'status' => 'active', 'billing_cycle' => 'monthly',
            'recurring_amount' => 899, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => '2026-12-28 00:00:00', 'config' => [],
        ]);
        if ($remote !== []) {
            $services->mergeRemote($id, $remote);
        }

        return $id;
    }

    /**
     * An active team membership of $member in the account of $owner.
     *
     * @param list<string> $permissions
     * @param list<int>|null $services null = all services
     */
    private function member(User $owner, User $member, array $permissions, ?array $services = null): void
    {
        $now = $this->clock()->nowString();
        $this->db->insert('nx_account_members', [
            'owner_id' => $owner->id, 'member_id' => $member->id, 'email' => $member->email, 'permissions' => implode(',', $permissions),
            'all_services' => $services === null ? 1 : 0, 'service_ids' => $services === null ? null : implode(',', $services),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'accepted_at' => $now,
        ]);
    }

    private static function assertNoInlineCode(string $html): void
    {
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline scripts.');
        self::assertDoesNotMatchRegularExpression('/\sstyle=|\son[a-z]+=/i', $html, 'No inline styles or event handlers.');
    }
}
