<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot\Command;

use Nebrix\Auth\User;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/** /invoices – open invoices of the linked account with links to pay them (ephemeral). */
final class InvoicesCommand extends CustomerCommand
{
    private const LIMIT = 10;

    public function definition(): array
    {
        return self::localized('invoices', 'Your open invoices', 'rechnungen', 'Ihre offenen Rechnungen');
    }

    protected function answer(Interaction $interaction, User $user): InteractionResponse
    {
        $language = $interaction->language();
        $rows = $this->context->db()->fetchAll(
            "SELECT `id`, `number`, `total`, `currency`, `due_at` FROM `nx_invoices` WHERE `user_id` = ? AND `status` = 'unpaid' ORDER BY `due_at` LIMIT " . (self::LIMIT + 1),
            [$user->id],
        );
        if ($rows === []) {
            return InteractionResponse::message($this->context->t($language, 'All invoices are paid.'));
        }
        $now = gmdate('Y-m-d H:i:s');
        $lines = [];
        foreach (array_slice($rows, 0, self::LIMIT) as $row) {
            $overdue = (string) $row['due_at'] < $now;
            $lines[] = sprintf(
                '%s [%s](%s) · %s · %s %s',
                $overdue ? '🔴' : '🟡',
                (string) $row['number'],
                $this->context->url('/invoices/' . (int) $row['id']),
                $this->context->money((int) $row['total'], (string) $row['currency'], $language),
                $this->context->t($language, $overdue ? 'overdue since' : 'due'),
                self::date((string) $row['due_at']),
            );
        }
        if (count($rows) > self::LIMIT) {
            $lines[] = $this->context->t($language, 'More invoices in the customer area.');
        }

        return InteractionResponse::embeds([[
            'title' => $this->context->t($language, 'Open invoices'),
            'color' => $this->context->color(),
            'description' => implode("\n", $lines),
        ]], true, [AccountCommand::linkRow($this->context->t($language, 'Pay invoices'), $this->context->url('/invoices'))]);
    }
}
