<?php

declare(strict_types=1);

namespace Nebrix\Discord;

use Nebrix\Discord\Bot\BotTokenStatus;
use Nebrix\Integration\Discord\DiscordRateLimited;
use Nebrix\Integration\IntegrationException;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Queue\JobHandler;
use Nebrix\Queue\PermanentJobFailure;

/**
 * Applies Discord roles: {"user_id": n} syncs a linked customer,
 * {"discord_id": "…", "remove": [roles]} cleans up after unlinking.
 * Refusals are not retried: a refused token (401) pauses all syncs until
 * it is replaced (BotTokenStatus), other refusals (403 missing permission,
 * role above the bot) are noted at the link.
 */
final class DiscordSyncJob implements JobHandler
{
    public function __construct(private readonly DiscordService $discord, private readonly BotTokenStatus $tokenStatus)
    {
    }

    public function handle(array $payload): void
    {
        try {
            if (isset($payload['user_id'])) {
                $this->discord->sync((int) $payload['user_id']);
            } elseif (isset($payload['discord_id'])) {
                $roles = array_values(array_filter(is_array($payload['remove'] ?? null) ? $payload['remove'] : [], 'is_string'));
                $this->discord->removeRoles((string) $payload['discord_id'], $roles);
            }
        } catch (DiscordRateLimited $limited) {
            throw new RetryLaterException('Discord rate limit.', max(1, (int) ceil($limited->retryAfter)));
        } catch (IntegrationException $exception) {
            $status = (int) $exception->httpStatus();
            if ($status === 401) {
                $this->tokenStatus->refused('role sync');

                throw new PermanentJobFailure('Discord refused the bot token (401) – replace it in Admin → Settings → Discord.', 0, $exception);
            }
            if ($status >= 400 && $status < 500) {
                if (isset($payload['user_id'])) {
                    $this->discord->syncFailed((int) $payload['user_id'], $exception->getMessage());
                }

                throw new PermanentJobFailure($exception->getMessage(), 0, $exception);
            }

            throw $exception;
        }
    }
}
