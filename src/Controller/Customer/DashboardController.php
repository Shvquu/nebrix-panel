<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Customer\SupportPin;
use Nebrix\Dashboard\DashboardLayout;
use Nebrix\Dashboard\DashboardWidgets;
use Nebrix\Dashboard\ServiceLabels;
use Nebrix\Database\Connection;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\RateLimiter;
use Nebrix\Settings\SettingsRepository;

/**
 * Customer portal start page: welcome strip and the widgets the customer
 * chose (onboarding checklist, KPIs, quick actions, categories, services,
 * finances, activity, tickets, status, Discord), in the customer's order
 * (DashboardLayout).
 */
final class DashboardController extends Controller
{
    private const LAYOUT_CHANGES_PER_WINDOW = 60;
    private const LAYOUT_WINDOW_SECONDS = 600;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
        private readonly SupportPin $supportPin,
        private readonly RateLimiter $limiter,
        private readonly \Nebrix\Status\StatusService $status,
        private readonly DashboardWidgets $widgets,
        private readonly DashboardLayout $layout,
        private readonly \Nebrix\Dashboard\Onboarding $onboarding,
        private readonly \Nebrix\Core\Clock $clock,
    ) {
    }

    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $unpaid = $this->db->fetchAll("SELECT `id`, `number`, `type`, `total`, `currency`, `due_at` FROM `nx_invoices` WHERE `user_id` = ? AND `status` = 'unpaid' ORDER BY `due_at`", [$user->id]);
        $widgets = $this->widgets->layout($user);
        $visible = array_values(array_map(static fn (array $w): string => $w['id'], array_filter($widgets, static fn (array $w): bool => $w['visible'])));

        return $this->render($request, 'customer/dashboard.twig', [
            'status_notices' => $this->status->banner(),
            'unpaid' => $unpaid,
            'unpaid_total' => array_sum(array_map(static fn (array $i): int => (int) $i['total'], $unpaid)),
            'notice' => $this->settings->string('branding.dashboard_welcome'),
            'currency' => $this->settings->string('general.default_currency') ?: 'EUR',
            'widgets' => $widgets,
            'visible_widgets' => $visible,
            'customize' => $request->query('customize') === '1',
            'label_colors' => ServiceLabels::COLOR_NAMES,
            // Welcome strip (always shown): greeting by the shop's local time and the support PIN popover.
            'greeting' => $this->greeting(),
            'support_pin' => $this->supportPin->forUser($user),
        ] + $this->widgets->data($user, $visible));
    }

    /** "Good morning" (5–11 h), "Good afternoon" (11–18 h) or "Good evening" in the shop's time zone. */
    private function greeting(): string
    {
        try {
            $zone = new \DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }
        $hour = (int) $this->clock->now()->setTimezone($zone)->format('G');

        return match (true) {
            $hour >= 5 && $hour < 11 => 'Good morning',
            $hour >= 11 && $hour < 18 => 'Good afternoon',
            default => 'Good evening',
        };
    }

    /**
     * Stores order and visibility of the widgets. Without JavaScript the
     * up/down buttons submit the form with "move" = "<widget>:up|down".
     */
    public function saveLayout(Request $request): Response
    {
        $user = $this->user($request);
        if (!$this->limiter->attempt('dash-layout:' . $user->id, self::LAYOUT_CHANGES_PER_WINDOW, self::LAYOUT_WINDOW_SECONDS)) {
            $this->flash($request, 'error', 'Too many changes. Please wait a moment and try again.');

            return $this->redirect('/dashboard');
        }
        $available = $this->widgets->available($user);
        $list = static fn (mixed $value): array => is_array($value) ? array_values(array_filter($value, static fn (mixed $id): bool => is_string($id) && in_array($id, $available, true))) : [];
        $order = $list($request->input('order'));
        $visible = $list($request->input('visible'));

        $move = $request->string('move');
        if (preg_match('/^([a-z]+):(up|down)$/', $move, $match) === 1) {
            $this->layout->save($user->id, DashboardLayout::move($order, $match[1], $match[2]), $visible);

            return $this->redirect('/dashboard?customize=1#customize');
        }
        $this->layout->save($user->id, $order, $visible);
        $this->flash($request, 'success', 'Your dashboard has been saved.');

        return $this->redirect('/dashboard');
    }

    /** Hides the onboarding checklist for good. */
    public function dismissOnboarding(Request $request): Response
    {
        $this->onboarding->dismiss($this->user($request)->id);
        $this->flash($request, 'success', 'The checklist has been hidden.');

        return $this->redirect('/dashboard');
    }

    public function resetLayout(Request $request): Response
    {
        $this->layout->reset($this->user($request)->id);
        $this->flash($request, 'success', 'The default dashboard has been restored.');

        return $this->redirect('/dashboard');
    }

    public function regenerateSupportPin(Request $request): Response
    {
        $user = $this->user($request);
        if (!$this->limiter->attempt('support-pin-new:' . $user->id, 5, 3600)) {
            $this->flash($request, 'error', 'Please wait a moment before requesting a new support PIN.');

            return $this->redirect('/dashboard');
        }
        $this->supportPin->regenerate($user);
        $this->audit($request, 'account.support_pin_renewed', 'user', $user->id);
        $this->flash($request, 'success', 'A new support PIN has been created.');

        return $this->redirect('/dashboard');
    }
}
