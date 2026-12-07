<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot\Command;

use Nebrix\Auth\User;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/** /account – overview of the linked customer account (ephemeral). */
final class AccountCommand extends CustomerCommand
{
    public function definition(): array
    {
        return self::localized('account', 'Overview of your customer account', 'konto', 'Übersicht über Ihr Kundenkonto');
    }

    protected function answer(Interaction $interaction, User $user): InteractionResponse
    {
        $db = $this->context->db();
        $language = $interaction->language();
        $services = (int) $db->fetchValue("SELECT COUNT(*) FROM `nx_services` WHERE `user_id` = ? AND `status` = 'active'", [$user->id]);
        $suspended = (int) $db->fetchValue("SELECT COUNT(*) FROM `nx_services` WHERE `user_id` = ? AND `status` = 'suspended'", [$user->id]);
        $currency = $this->context->settings()->string('general.default_currency') ?: 'EUR';
        $invoices = $db->fetchOne("SELECT COUNT(*) AS `n`, COALESCE(SUM(CASE WHEN `currency` = ? THEN `total` ELSE 0 END), 0) AS `total` FROM `nx_invoices` WHERE `user_id` = ? AND `status` = 'unpaid'", [$currency, $user->id]) ?? ['n' => 0, 'total' => 0];
        $tickets = (int) $db->fetchValue("SELECT COUNT(*) FROM `nx_tickets` WHERE `user_id` = ? AND `status` <> 'closed'", [$user->id]);

        $fields = [
            ['name' => $this->context->t($language, 'Active services'), 'value' => (string) $services . ($suspended > 0 ? ' · ' . $this->context->t($language, ':n suspended', ['n' => $suspended]) : ''), 'inline' => true],
            ['name' => $this->context->t($language, 'Credit'), 'value' => $this->context->money($user->creditBalance, $currency, $language), 'inline' => true],
            ['name' => $this->context->t($language, 'Open invoices'), 'value' => (int) $invoices['n'] > 0 ? (int) $invoices['n'] . ' · ' . $this->context->money((int) $invoices['total'], $currency, $language) : '0', 'inline' => true],
            ['name' => $this->context->t($language, 'Open tickets'), 'value' => (string) $tickets, 'inline' => true],
        ];

        return InteractionResponse::embeds([[
            'title' => $this->context->t($language, 'Your customer account'),
            'color' => $this->context->color(),
            'fields' => $fields,
            'url' => $this->context->url('/dashboard'),
        ]], true, [self::linkRow($this->context->t($language, 'Open the customer area'), $this->context->url('/dashboard'))]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function linkRow(string $label, string $url): array
    {
        return ['type' => 1, 'components' => [['type' => 2, 'style' => 5, 'label' => mb_substr($label, 0, 80), 'url' => $url]]];
    }
}
