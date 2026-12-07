<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Status\StatusService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The status page in Discord: a status board message (kind status_board,
 * ref "board") and one message per published incident or maintenance
 * (kind status_incident, ref = incident ID) with its latest update.
 *
 * sync() runs every minute (scheduler) and after changes in
 * Admin → Status page; DiscordMessenger skips unchanged messages, so only
 * real changes reach Discord. Resolved incidents keep their message (it
 * shows "Resolved"); unpublished or deleted ones lose it.
 */
final class StatusAnnouncer
{
    public const BOARD_REF = 'board';

    private const STATE_KEY = 'status.board';

    public function __construct(
        private readonly AnnounceChannels $channels,
        private readonly StatusMessages $messages,
        private readonly StatusService $status,
        private readonly BotContext $context,
        private readonly BotState $state,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{board: bool, incidents: int, removed: int}
     */
    public function sync(): array
    {
        $enabled = $this->channels->enabled(AnnounceChannels::STATUS_BOARD);
        $posted = $this->channels->postedRefs(AnnounceChannels::STATUS_INCIDENT);
        if (!$enabled && $posted === []) {
            return ['board' => false, 'incidents' => 0, 'removed' => 0];
        }
        $overview = $this->status->overview();
        $published = [];
        foreach ([...$overview['active'], ...$overview['upcoming'], ...$overview['history']] as $incident) {
            $published[(string) $incident['id']] = $incident;
        }

        // Unpublished or deleted entries lose their message (also while the feature is switched off).
        $removed = 0;
        foreach ($posted as $ref) {
            if (isset($published[$ref])) {
                continue;
            }
            // Resolved more than 14 days ago: not in the overview any more, the message keeps its last state.
            $visible = $this->db->fetchValue('SELECT `is_published` FROM `nx_status_incidents` WHERE `id` = ?', [(int) $ref]);
            if ($visible === null || !(bool) $visible) {
                $this->channels->remove(AnnounceChannels::STATUS_INCIDENT, $ref);
                $removed++;
            }
        }

        if (!$enabled) {
            return ['board' => false, 'incidents' => 0, 'removed' => $removed];
        }
        $channel = (string) $this->channels->channel(AnnounceChannels::STATUS_BOARD);
        $language = $this->context->channelLanguage();

        $incidents = 0;
        // Oldest first, so new messages appear in the order the entries start.
        uasort($published, static fn (array $a, array $b): int => [(string) $a['starts_at'], (int) $a['id']] <=> [(string) $b['starts_at'], (int) $b['id']]);
        foreach ($published as $ref => $incident) {
            $ref = (string) $ref;
            // Entries resolved before the feature was switched on are not posted afterwards.
            if ($incident['resolved_at'] !== null && !in_array($ref, $posted, true)) {
                continue;
            }
            $mention = $incident['type'] === StatusService::INCIDENT
                ? $this->channels->mention($this->channels->role(AnnounceChannels::STATUS_INCIDENT))
                : $this->channels->mention(null);
            $this->channels->publish(AnnounceChannels::STATUS_INCIDENT, $ref, $channel, $mention + ['embeds' => [$this->messages->incidentEmbed($incident, $language)]]);
            $incidents++;
        }

        $this->channels->publish(AnnounceChannels::STATUS_BOARD, self::BOARD_REF, $channel, $this->board($overview, $language));

        return ['board' => true, 'incidents' => $incidents, 'removed' => $removed];
    }

    /** sync() for the admin pages: a failure is logged and never breaks the change itself. */
    public function syncSafely(): void
    {
        try {
            $this->sync();
        } catch (Throwable $exception) {
            $this->logger->error('Discord status sync failed', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * The board with "last updated": the time its content last changed
     * (rendered relative by Discord), so an unchanged board is not edited.
     *
     * @param array{state: string, groups: array<string, list<array<string, mixed>>>, active: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, history: list<array<string, mixed>>} $overview
     * @return array<string, mixed>
     */
    private function board(array $overview, string $language): array
    {
        $embed = $this->messages->boardEmbed($overview, $language);
        $hash = hash('sha256', (string) json_encode($embed, JSON_UNESCAPED_UNICODE));
        [$storedHash, $changedAt] = array_pad(explode('|', (string) $this->state->get(self::STATE_KEY), 2), 2, '');
        if ($storedHash !== $hash || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $changedAt) !== 1) {
            $changedAt = $this->clock->nowString();
            $this->state->set(self::STATE_KEY, $hash . '|' . $changedAt);
        }
        $embed['fields'][] = ['name' => $this->context->t($language, 'Last updated'), 'value' => StatusMessages::timestamp($changedAt, 'R')];
        $embed['timestamp'] = StatusMessages::iso($changedAt);

        return ['content' => '', 'allowed_mentions' => ['parse' => []], 'embeds' => [$embed]];
    }
}
