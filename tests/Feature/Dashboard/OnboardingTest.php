<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use Nebrix\Auth\User;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Onboarding checklist: shown after the first order, steps detected from
 * the account, hidden when complete or dismissed.
 */
final class OnboardingTest extends FeatureTestCase
{
    use DashboardHelpers;

    private function order(User $user): void
    {
        $now = $this->clock()->nowString();
        $this->db->insert('nx_orders', ['number' => 'ORD-' . bin2hex(random_bytes(3)), 'user_id' => $user->id, 'status' => 'pending', 'currency' => 'EUR', 'total' => 1000, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @return list<string> link targets of the steps, "+" prefix = done */
    private function steps(string $body): array
    {
        preg_match('#<ol class="dash-steps">(.*?)</ol>#s', $body, $list);
        preg_match_all('#<li class="dash-step( is-done)?">.*?<a href="([^"]+)">#s', $list[1] ?? '', $matches, PREG_SET_ORDER);

        return array_map(static fn (array $m): string => ($m[1] !== '' ? '+' : '') . $m[2], $matches);
    }

    public function testShownAfterTheFirstOrderWithDetectedSteps(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        self::assertStringNotContainsString('data-widget="onboarding"', $this->get('/dashboard')->body(), 'Not before the first order.');

        $this->order($user);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-widget="onboarding"', $body);
        self::assertSame(['/services', '/account/two-factor/setup', '/account/notifications'], $this->steps($body), 'No SSH step without a server, no payment methods offered.');
        self::assertStringContainsString('<progress class="dash-progress" max="3" value="0"', $body);
        self::assertStringContainsString('0 of 3 steps completed', $body);
        self::assertNoInlineCode($body);

        // A server: the service step is done, the SSH key step appears.
        $this->service($user, ['category' => 'lxc']);
        $body = $this->get('/dashboard')->body();
        self::assertSame(['+/services', '/account/ssh-keys', '/account/two-factor/setup', '/account/notifications'], $this->steps($body));

        $now = $this->clock()->nowString();
        $this->db->insert('nx_ssh_keys', ['user_id' => $user->id, 'name' => 'laptop', 'type' => 'ssh-ed25519', 'bits' => 256, 'public_key' => 'ssh-ed25519 AAAA test', 'fingerprint' => 'SHA256:test', 'created_at' => $now]);
        $this->post('/account/notifications', ['email' => ['payment_received', 'service_ready']]);
        $body = $this->get('/dashboard')->body();
        self::assertSame(['+/services', '+/account/ssh-keys', '/account/two-factor/setup', '+/account/notifications'], $this->steps($body));

        // Saved payment methods offered: one more step.
        $settings = $this->app->container()->get(SettingsRepository::class);
        foreach (['payments.stripe.enabled' => true, 'payments.stripe.secret_key' => 'sk_test_abc123', 'payments.stripe.saved_methods' => true] as $key => $value) {
            $settings->set($key, $value);
        }
        self::assertContains('/account/payment-methods', $this->steps($this->get('/dashboard')->body()));
        $this->db->insert('nx_payment_methods', ['user_id' => $user->id, 'external_id' => 'pm_test', 'customer_ref' => 'cus_test', 'type' => 'card', 'is_default' => 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        self::assertContains('+/account/payment-methods', $this->steps($this->get('/dashboard')->body()));

        // Everything done: the checklist disappears.
        $this->db->update('nx_users', ['two_factor_enabled_at' => $now], ['id' => $user->id]);
        self::assertStringNotContainsString('data-widget="onboarding"', $this->get('/dashboard')->body());
    }

    public function testTheChecklistCanBeDismissed(): void
    {
        $user = $this->createUser();
        $this->order($user);
        $this->actingAs($user);

        self::assertSame(419, $this->post('/dashboard/onboarding/dismiss', [], false)->status());
        self::assertStringContainsString('data-widget="onboarding"', $this->get('/dashboard')->body());

        $this->assertRedirect($this->post('/dashboard/onboarding/dismiss'), '/dashboard');
        $body = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('data-widget="onboarding"', $body);
        self::assertStringNotContainsString('value="onboarding"', $body, 'Not offered in the customize panel any more.');

        $this->post('/dashboard/layout/reset');
        self::assertStringNotContainsString('data-widget="onboarding"', $this->get('/dashboard')->body(), 'Restoring the default layout keeps it dismissed.');

        // Dismissing is per user.
        $other = $this->createUser();
        $this->order($other);
        $this->actingAs($other);
        self::assertStringContainsString('data-widget="onboarding"', $this->get('/dashboard')->body());
    }

    public function testTeamMembersWithoutOwnOrdersSeeNoChecklist(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        $this->service($owner);
        $this->order($owner);
        $this->member($owner, $member, ['services.view']);
        $this->actingAs($member);

        self::assertStringNotContainsString('data-widget="onboarding"', $this->get('/dashboard')->body());
    }

    public function testTheChecklistCanBeHiddenLikeAnyWidget(): void
    {
        $user = $this->createUser();
        $this->order($user);
        $this->actingAs($user);
        $order = ['onboarding', 'services', 'invoices', 'credit', 'figures', 'tickets', 'news'];
        $this->post('/dashboard/layout', ['order' => $order, 'visible' => array_slice($order, 1)]);

        $body = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('data-widget="onboarding"', $body);
        self::assertStringContainsString('name="visible[]" value="onboarding">', $body, 'Still offered (unchecked).');
    }
}
