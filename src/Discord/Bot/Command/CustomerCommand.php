<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot\Command;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Auth\User;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\CommandHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/**
 * Commands that show the data of the linked customer account. Answers are
 * always ephemeral (only the asking user sees them) and only cover the
 * account linked to the Discord user who asked.
 */
abstract class CustomerCommand implements CommandHandler
{
    public function __construct(protected readonly BotContext $context)
    {
    }

    public function enabled(): bool
    {
        return $this->context->settings()->bool('discord.enabled');
    }

    final public function handle(Interaction $interaction): InteractionResponse
    {
        $user = $this->context->customer($interaction);
        if ($user === null) {
            return InteractionResponse::message($this->context->t($interaction, 'Your Discord account is not linked with a customer account yet. Link it in the customer area under Account → Communication: :url', ['url' => '<' . $this->context->url('/account/communication') . '>']));
        }

        return $this->answer($interaction, $user);
    }

    abstract protected function answer(Interaction $interaction, User $user): InteractionResponse;

    /** Discord renders the timestamp in the reader's time zone and language. */
    protected static function date(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '–';
        }

        return '<t:' . (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp() . ':d>';
    }

    /**
     * @return array<string, mixed>
     */
    protected static function localized(string $name, string $description, string $deName, string $deDescription): array
    {
        return [
            'name' => $name,
            'type' => 1,
            'description' => $description,
            'name_localizations' => ['de' => $deName],
            'description_localizations' => ['de' => $deDescription],
            'dm_permission' => false,
        ];
    }
}
