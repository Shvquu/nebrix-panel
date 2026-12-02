<?php

declare(strict_types=1);

namespace Nebrix\Account;

use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;

/**
 * Interface language and credit auto-pay preference of a customer: the one
 * validation and update path shared by the profile form (which used to carry
 * both fields) and the settings page (Account › Settings).
 */
final class AccountPreferences
{
    /** Theme choices of the nx_theme cookie (ui/shell.js writes the same values; "system" deletes the cookie). */
    public const THEMES = ['light', 'dark', 'system'];

    private const LANGUAGE_NAMES = ['en' => 'English', 'de' => 'Deutsch'];

    public function __construct(
        private readonly UserRepository $users,
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Languages customers may choose (Settings › General › Available languages).
     *
     * @return array<string, string> code => name
     */
    public function languages(): array
    {
        $available = $this->settings->list('general.available_languages') ?: ['en'];

        return array_intersect_key(self::LANGUAGE_NAMES, array_flip($available)) ?: ['en' => 'English'];
    }

    /** Validation rule of the language field. */
    public function languageRule(bool $required = true): string
    {
        return ($required ? 'required' : 'nullable') . '|in:' . implode(',', array_keys($this->languages()));
    }

    /** Stores the interface language and whether renewals are paid from the credit balance. */
    public function save(int $userId, string $language, bool $autoPayCredit): void
    {
        $this->users->update($userId, ['language' => $language, 'auto_pay_credit' => $autoPayCredit ? 1 : 0]);
    }
}
