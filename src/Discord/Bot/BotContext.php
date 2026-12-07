<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Auth\User;
use Nebrix\Authorization\Gate;
use Nebrix\Authorization\Permission;
use Nebrix\Billing\Money;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;

/**
 * What every bot feature needs: who is asking (the panel account linked to
 * the Discord user), staff rights, texts in the user's language, links into
 * the panel and the configured server.
 *
 * Identity comes only from the signed interaction (Discord user ID) and the
 * account link the customer confirmed with OAuth2 (nx_discord_links).
 * Staff rights are the panel permissions of the linked staff account –
 * Discord roles are never enough.
 */
final class BotContext
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $userRepository,
        private readonly Gate $gate,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
        private readonly Config $config,
    ) {
    }

    /** The configured server (guild) ID, empty when not set. */
    public function guildId(): string
    {
        return $this->settings->string('discord.guild_id');
    }

    public function botToken(): string
    {
        return $this->settings->string('discord.bot_token');
    }

    public function applicationId(): string
    {
        return $this->settings->string('discord.client_id');
    }

    /**
     * The active panel account linked to the Discord user, or null.
     */
    public function linkedUser(string $discordId): ?User
    {
        if (!Interaction::isSnowflake($discordId)) {
            return null;
        }
        // Not cached: the gateway worker runs for days, and an unlinked or
        // blocked account must lose its access with the next event.
        $userId = $this->db->fetchValue('SELECT `user_id` FROM `nx_discord_links` WHERE `discord_id` = ?', [$discordId]);
        $user = $userId === null ? null : $this->userRepository->find((int) $userId);

        return $user !== null && $user->isActive() ? $user : null;
    }

    /** The linked customer account of the user who interacts. */
    public function customer(Interaction $interaction): ?User
    {
        return $this->linkedUser($interaction->userId);
    }

    /**
     * The linked staff account, only if it holds $permission in the panel.
     */
    public function staff(Interaction $interaction, string $permission): ?User
    {
        $user = $this->linkedUser($interaction->userId);

        return $user !== null && $this->isStaffWith($user, $permission) ? $user : null;
    }

    /**
     * The same conditions as the admin area (RequireStaff): a staff role with
     * admin access, the second factor when staff must use one, and the
     * permission. Role permissions are re-read, so the long-running gateway
     * worker sees changes to roles at once.
     */
    public function isStaffWith(User $user, string $permission): bool
    {
        if (!$user->roleIsStaff) {
            return false;
        }
        $this->gate->flush();
        if (!$this->gate->allows($user, Permission::ADMIN_ACCESS) || !$this->gate->allows($user, $permission)) {
            return false;
        }

        return !$this->settings->bool('auth.staff_require_2fa') || $user->hasTwoFactor();
    }

    /**
     * Text in the language of the Discord client (German or English).
     *
     * @param array<string, string|int|float> $replace
     */
    public function t(Interaction|string $language, string $message, array $replace = []): string
    {
        $locale = $language instanceof Interaction ? $language->language() : $language;

        return $this->translator->translateTo($locale, $message, $replace);
    }

    /** Language of messages posted to channels (the shop's default language). */
    public function channelLanguage(): string
    {
        $language = $this->settings->string('general.default_language');

        return in_array($language, ['de', 'en'], true) ? $language : 'de';
    }

    /** Absolute URL into the panel. */
    public function url(string $path): string
    {
        return rtrim($this->config->string('app.url'), '/') . '/' . ltrim($path, '/');
    }

    public function money(int $minor, ?string $currency, string $language): string
    {
        return Money::format($minor, $currency ?? ($this->settings->string('general.default_currency') ?: 'EUR'), $language);
    }

    /** Brand colour for embeds (decimal RGB). */
    public function color(): int
    {
        $hex = ltrim($this->settings->string('branding.primary_color') ?: '#7545F5', '#');

        return preg_match('/^[0-9a-fA-F]{6}$/', $hex) === 1 ? (int) hexdec($hex) : 0x7545F5;
    }

    public function brand(): string
    {
        return $this->settings->string('general.company_name') ?: 'Nebrix';
    }

    /**
     * Discord markdown of user or staff supplied text is shown literally;
     * mentions are never resolved anyway (allowed_mentions).
     */
    public static function escape(string $text): string
    {
        $text = (string) preg_replace('/([\\\\*_~`|\[\]()<>])/u', '\\\\$1', $text);

        // Headings, quotes and lists only exist at the start of a line.
        return (string) preg_replace('/^([#>-])/mu', '\\\\$1', $text);
    }

    public function settings(): SettingsRepository
    {
        return $this->settings;
    }

    public function db(): Connection
    {
        return $this->db;
    }
}
