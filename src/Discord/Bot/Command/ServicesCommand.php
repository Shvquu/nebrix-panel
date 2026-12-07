<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot\Command;

use Nebrix\Auth\User;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/** /services – the services of the linked account (ephemeral, at most 15). */
final class ServicesCommand extends CustomerCommand
{
    private const LIMIT = 15;

    public function definition(): array
    {
        return self::localized('services', 'Your services and their state', 'dienste', 'Ihre Dienste und deren Zustand');
    }

    protected function answer(Interaction $interaction, User $user): InteractionResponse
    {
        $language = $interaction->language();
        $rows = $this->context->db()->fetchAll(
            "SELECT `id`, `name`, `status`, `next_due_at` FROM `nx_services` WHERE `user_id` = ? AND `status` IN ('active', 'suspended', 'pending', 'provisioning') ORDER BY FIELD(`status`, 'suspended', 'active', 'provisioning', 'pending'), `name` LIMIT " . (self::LIMIT + 1),
            [$user->id],
        );
        if ($rows === []) {
            return InteractionResponse::message($this->context->t($language, 'You have no services yet.'), true, ['components' => [AccountCommand::linkRow($this->context->t($language, 'Order now'), $this->context->url('/store'))]]);
        }
        $icons = ['active' => '🟢', 'suspended' => '🔴', 'pending' => '🟡', 'provisioning' => '🟡'];
        $lines = [];
        foreach (array_slice($rows, 0, self::LIMIT) as $row) {
            $status = (string) $row['status'];
            $lines[] = sprintf(
                '%s [%s](%s) · %s · %s %s',
                $icons[$status] ?? '⚪',
                BotContext::escape(mb_substr((string) $row['name'], 0, 80)),
                $this->context->url('/services/' . (int) $row['id']),
                $this->context->t($language, $status),
                $this->context->t($language, 'due'),
                self::date($row['next_due_at'] !== null ? (string) $row['next_due_at'] : null),
            );
        }
        if (count($rows) > self::LIMIT) {
            $lines[] = $this->context->t($language, 'More services in the customer area.');
        }

        return InteractionResponse::embeds([[
            'title' => $this->context->t($language, 'Your services'),
            'color' => $this->context->color(),
            'description' => implode("\n", $lines),
        ]], true, [AccountCommand::linkRow($this->context->t($language, 'All services'), $this->context->url('/services'))]);
    }
}
