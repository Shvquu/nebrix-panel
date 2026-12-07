<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\PresenceProvider;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Status\StatusService;

/**
 * Bot status from the status page: "All systems operational" (online),
 * "1 incident" (idle, dnd for outages), "Maintenance in progress" (idle),
 * in the language of the channel messages. Off with discord_status.presence.
 */
final class StatusPresence implements PresenceProvider
{
    public function __construct(
        private readonly StatusService $status,
        private readonly StatusMessages $messages,
        private readonly BotContext $context,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function presence(): ?array
    {
        if (!$this->settings->bool('discord_status.presence')) {
            return null;
        }

        return $this->messages->presence($this->status->overview(), $this->context->channelLanguage());
    }
}
