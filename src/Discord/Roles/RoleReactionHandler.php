<?php

declare(strict_types=1);

namespace Nebrix\Discord\Roles;

use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Bot\GatewayEventHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Gateway\GatewaySession;

/**
 * Reaction roles: a reaction on a role panel message (reaction mode) gives
 * the role, removing it takes the role back. The panel is found through
 * the message the panel owns (nx_discord_messages), the role through the
 * emoji configured on that panel. Bots and the bot itself are ignored; the
 * role change runs in the job queue (rate limits are retried there).
 */
final class RoleReactionHandler implements GatewayEventHandler
{
    public function __construct(
        private readonly DiscordMessenger $messenger,
        private readonly RolePanelService $panels,
        private readonly RoleGuard $guard,
    ) {
    }

    public function intents(): int
    {
        return GatewaySession::INTENT_GUILD_MESSAGE_REACTIONS;
    }

    public function events(): array
    {
        return ['MESSAGE_REACTION_ADD', 'MESSAGE_REACTION_REMOVE'];
    }

    public function handle(string $event, array $data): void
    {
        $userId = (string) ($data['user_id'] ?? '');
        $messageId = (string) ($data['message_id'] ?? '');
        $channelId = (string) ($data['channel_id'] ?? '');
        $member = is_array($data['member'] ?? null) ? $data['member'] : [];
        $user = is_array($member['user'] ?? null) ? $member['user'] : [];
        if (!Interaction::isSnowflake($userId) || !Interaction::isSnowflake($messageId) || !Interaction::isSnowflake($channelId)
            || ($user['bot'] ?? false) === true || $userId === $this->guard->knownBotUserId()) {
            return;
        }
        $row = $this->messenger->byMessageId($messageId);
        if ($row === null || $row['kind'] !== RolePanelService::KIND || !ctype_digit((string) $row['ref'])) {
            return;
        }
        $roles = array_values(array_filter(array_map('strval', is_array($member['roles'] ?? null) ? $member['roles'] : []), Interaction::isSnowflake(...)));
        $this->panels->react((int) $row['ref'], $userId, is_array($data['emoji'] ?? null) ? $data['emoji'] : [], $event === 'MESSAGE_REACTION_ADD', $roles, $channelId, $messageId);
    }
}
