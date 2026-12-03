<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Account\AccountPreferences;
use Nebrix\Core\Clock;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Settings\SettingsRepository;

/**
 * Account › Settings: interface language, theme (nx_theme cookie), automatic
 * payment from credit, links to the dashboard layout reset and the
 * notification pages. E-mail address and password are not changed here –
 * they stay on the profile and security pages with their re-authentication.
 */
final class SettingsController extends Controller
{
    private const COOKIE_YEAR = 31536000;

    public function __construct(
        private readonly AccountPreferences $preferences,
        private readonly SettingsRepository $settings,
        private readonly Clock $clock,
    ) {
    }

    public function show(Request $request): Response
    {
        $user = $this->user($request);

        return $this->render($request, 'account/settings.twig', [
            'languages' => $this->preferences->languages(),
            'language' => (string) ($user->attribute('language') ?? 'en'),
            'theme_choice' => $this->themeChoice($request),
            'auto_pay_credit' => (int) ($user->attribute('auto_pay_credit') ?? 1) === 1,
            'credit_auto_pay_available' => $this->settings->bool('billing.auto_pay_credit') && $this->settings->bool('payments.credit.enabled'),
            'communication_available' => $this->settings->bool('newsletter.enabled') || $this->settings->bool('reviews.enabled'),
        ]);
    }

    public function update(Request $request): Response
    {
        $user = $this->user($request);
        // Only these three fields are accepted; e-mail, password and personal data are never touched here.
        $data = $this->validate($request, [
            'language' => $this->preferences->languageRule(),
            'theme' => 'required|in:' . implode(',', AccountPreferences::THEMES),
            'auto_pay_credit' => 'bool',
        ]);
        $language = (string) $data['language'];
        $theme = (string) $data['theme'];
        $autoPay = (bool) $data['auto_pay_credit'];

        $this->preferences->save($user->id, $language, $autoPay);
        $this->audit($request, 'account.settings_updated', 'user', $user->id, ['language' => $language, 'theme' => $theme, 'auto_pay_credit' => $autoPay]);
        $this->flash($request, 'success', 'Your settings have been saved.');

        return $this->withTheme($this->redirect('/account/settings'), $request, $theme);
    }

    /** The stored choice: the cookie value, or the operator's default theme when there is none. */
    private function themeChoice(Request $request): string
    {
        $cookie = $request->cookie('nx_theme');
        if (in_array($cookie, AccountPreferences::THEMES, true)) {
            return (string) $cookie;
        }
        $default = $this->settings->string('branding.default_theme');

        return in_array($default, AccountPreferences::THEMES, true) ? $default : 'system';
    }

    /**
     * Writes the nx_theme cookie exactly like ui/shell.js: the choice for a year
     * ("system" is stored too, so it wins over the operator's default theme).
     * Not HttpOnly, because the top-bar menu keeps writing it.
     */
    private function withTheme(Response $response, Request $request, string $theme): Response
    {
        $now = $this->clock->now()->getTimestamp();
        $options = ['path' => '/', 'secure' => $request->isSecure(), 'httponly' => false, 'samesite' => 'Lax'];
        return $response->withCookie('nx_theme', $theme, $options + ['expires' => $now + self::COOKIE_YEAR]);
    }
}
