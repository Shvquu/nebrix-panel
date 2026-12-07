<?php

declare(strict_types=1);

namespace Nebrix\Discord\Giveaways;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Authorization\Permission;
use Nebrix\Core\Clock;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\CommandHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;
use Nebrix\Security\ValidationException;

/**
 * /giveaway start|end|reroll for staff. Only a linked panel staff account
 * with the permission "discord.manage" may use it; the command's default
 * member permission (Manage Server) only hides it from other members.
 */
final class GiveawayCommand implements CommandHandler
{
    public function __construct(
        private readonly BotContext $context,
        private readonly GiveawayService $giveaways,
        private readonly Clock $clock,
    ) {
    }

    public function enabled(): bool
    {
        return $this->context->settings()->bool('discord.giveaways_enabled');
    }

    public function definition(): array
    {
        $id = static fn (string $description, string $de): array => [
            'type' => 4, 'name' => 'id', 'description' => $description, 'description_localizations' => ['de' => $de],
            'required' => true, 'min_value' => 1,
        ];

        return [
            'name' => 'giveaway',
            'type' => 1,
            'description' => 'Start, end or reroll giveaways (staff)',
            'name_localizations' => ['de' => 'gewinnspiel'],
            'description_localizations' => ['de' => 'Gewinnspiele starten, beenden oder neu auslosen (Team)'],
            'dm_permission' => false,
            // Only a hint for Discord's UI (Manage Server); handle() checks the panel permission.
            'default_member_permissions' => '32',
            'options' => [
                [
                    'type' => 1, 'name' => 'start', 'description' => 'Start a giveaway',
                    'name_localizations' => ['de' => 'start'], 'description_localizations' => ['de' => 'Ein Gewinnspiel starten'],
                    'options' => [
                        ['type' => 3, 'name' => 'prize', 'description' => 'What can be won', 'name_localizations' => ['de' => 'preis'], 'description_localizations' => ['de' => 'Was es zu gewinnen gibt'], 'required' => true, 'max_length' => 200],
                        ['type' => 3, 'name' => 'duration', 'description' => 'Duration, e.g. 1d 2h or 30m (at most 30 days)', 'name_localizations' => ['de' => 'dauer'], 'description_localizations' => ['de' => 'Dauer, z. B. 1d 2h oder 30m (höchstens 30 Tage)'], 'required' => true, 'max_length' => 40],
                        ['type' => 4, 'name' => 'winners', 'description' => 'Number of winners (1–20)', 'name_localizations' => ['de' => 'gewinner'], 'description_localizations' => ['de' => 'Anzahl der Gewinner (1–20)'], 'min_value' => 1, 'max_value' => GiveawayService::MAX_WINNERS],
                        ['type' => 7, 'name' => 'channel', 'description' => 'Channel (default: this channel)', 'name_localizations' => ['de' => 'kanal'], 'description_localizations' => ['de' => 'Kanal (Standard: dieser Kanal)'], 'channel_types' => [0, 5]],
                        ['type' => 3, 'name' => 'requirement', 'description' => 'Who may enter', 'name_localizations' => ['de' => 'voraussetzung'], 'description_localizations' => ['de' => 'Wer teilnehmen darf'], 'choices' => [
                            ['name' => 'Everyone', 'name_localizations' => ['de' => 'Alle'], 'value' => 'none'],
                            ['name' => 'Linked customer account', 'name_localizations' => ['de' => 'Verknüpftes Kundenkonto'], 'value' => 'linked'],
                            ['name' => 'Customer with an active service', 'name_localizations' => ['de' => 'Kunde mit aktivem Dienst'], 'value' => 'active_service'],
                            ['name' => 'Role', 'name_localizations' => ['de' => 'Rolle'], 'value' => 'role'],
                        ]],
                        ['type' => 8, 'name' => 'role', 'description' => 'Required role (requirement "Role")', 'name_localizations' => ['de' => 'rolle'], 'description_localizations' => ['de' => 'Erforderliche Rolle (Voraussetzung „Rolle“)']],
                        ['type' => 3, 'name' => 'description', 'description' => 'Additional text', 'name_localizations' => ['de' => 'beschreibung'], 'description_localizations' => ['de' => 'Zusätzlicher Text'], 'max_length' => 1500],
                    ],
                ],
                [
                    'type' => 1, 'name' => 'end', 'description' => 'End a giveaway now and draw the winners',
                    'name_localizations' => ['de' => 'beenden'], 'description_localizations' => ['de' => 'Ein Gewinnspiel jetzt beenden und auslosen'],
                    'options' => [$id('Number of the giveaway', 'Nummer des Gewinnspiels')],
                ],
                [
                    'type' => 1, 'name' => 'reroll', 'description' => 'Draw a new winner',
                    'name_localizations' => ['de' => 'neu-auslosen'], 'description_localizations' => ['de' => 'Einen neuen Gewinner auslosen'],
                    'options' => [
                        $id('Number of the giveaway', 'Nummer des Gewinnspiels'),
                        ['type' => 6, 'name' => 'user', 'description' => 'Winner to replace (empty: draw one more winner)', 'name_localizations' => ['de' => 'gewinner'], 'description_localizations' => ['de' => 'Zu ersetzender Gewinner (leer: einen weiteren Gewinner auslosen)']],
                    ],
                ],
            ],
        ];
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        $staff = $this->context->staff($interaction, Permission::DISCORD_MANAGE);
        if ($staff === null) {
            return InteractionResponse::message($this->context->t($interaction, 'Only linked staff accounts with the panel permission "discord.manage" can manage giveaways.'));
        }
        $language = $interaction->language();
        $options = $interaction->options();

        try {
            return match ($options['_sub'] ?? '') {
                'start' => $this->start($interaction, $options, $staff->id),
                'end' => $this->end($interaction, (int) ($options['id'] ?? 0), $staff->id),
                'reroll' => $this->reroll($interaction, (int) ($options['id'] ?? 0), isset($options['user']) ? (string) $options['user'] : null, $staff->id),
                default => InteractionResponse::message($this->context->t($language, 'This command is not available.')),
            };
        } catch (ValidationException $exception) {
            return InteractionResponse::message($this->context->t($language, $exception->first()));
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function start(Interaction $interaction, array $options, int $staffId): InteractionResponse
    {
        $seconds = GiveawayService::parseDuration((string) ($options['duration'] ?? ''));
        if ($seconds === null || $seconds > GiveawayService::MAX_DURATION) {
            return InteractionResponse::message($this->context->t($interaction, 'Enter the duration like "1d 2h" or "30m" (at most 30 days).'));
        }
        $channel = isset($options['channel']) ? (string) $options['channel'] : (string) $interaction->channelId;
        $role = isset($options['role']) ? (string) $options['role'] : '';
        $requirement = (string) ($options['requirement'] ?? ($role !== '' ? 'role' : 'none'));
        $id = $this->giveaways->create([
            'prize' => (string) ($options['prize'] ?? ''),
            'description' => (string) ($options['description'] ?? ''),
            'channel_id' => $channel,
            'winners_count' => (int) ($options['winners'] ?? 1),
            'ends_at' => $this->clock->now()->modify('+' . $seconds . ' seconds')->format('Y-m-d H:i:s'),
            'requirement' => $requirement,
            'requirement_role_id' => $role,
        ], $staffId, null, 'discord');
        $giveaway = $this->giveaways->find($id) ?? [];
        $end = (new DateTimeImmutable((string) ($giveaway['ends_at'] ?? 'now'), new DateTimeZone('UTC')))->getTimestamp();

        return InteractionResponse::message($this->context->t($interaction, 'Giveaway #:id started in :channel. It ends :end.', ['id' => $id, 'channel' => '<#' . $channel . '>', 'end' => '<t:' . $end . ':R>']));
    }

    private function end(Interaction $interaction, int $id, int $staffId): InteractionResponse
    {
        $winners = $this->giveaways->endNow($id, $staffId, null, 'discord');
        if ($winners === null) {
            return InteractionResponse::message($this->context->t($interaction, 'Giveaway #:id is not running.', ['id' => $id]));
        }
        if ($winners === []) {
            return InteractionResponse::message($this->context->t($interaction, 'Giveaway #:id ended without valid entries.', ['id' => $id]));
        }

        return InteractionResponse::message($this->context->t($interaction, 'Giveaway #:id ended. Winners: :winners', ['id' => $id, 'winners' => self::mentions($winners)]));
    }

    private function reroll(Interaction $interaction, int $id, ?string $replace, int $staffId): InteractionResponse
    {
        $winner = $this->giveaways->reroll($id, $replace !== null && Interaction::isSnowflake($replace) ? $replace : null, $staffId, null, 'discord');
        if ($winner === null) {
            return InteractionResponse::message($this->context->t($interaction, 'There are no entries left to draw from.'));
        }

        return InteractionResponse::message($this->context->t($interaction, 'New winner of giveaway #:id: :winner', ['id' => $id, 'winner' => self::mentions([$winner])]));
    }

    /**
     * @param list<string> $users
     */
    private static function mentions(array $users): string
    {
        return implode(', ', array_map(static fn (string $user): string => '<@' . $user . '>', $users));
    }
}
