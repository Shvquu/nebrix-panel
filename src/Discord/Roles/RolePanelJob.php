<?php

declare(strict_types=1);

namespace Nebrix\Discord\Roles;

use Nebrix\Integration\Discord\DiscordRateLimited;
use Nebrix\Integration\IntegrationException;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Queue\JobHandler;
use Nebrix\Queue\PermanentJobFailure;

/**
 * Queued work of the role panels:
 * - {"op": "change", "panel_id", "user", "add": [...], "remove": [...]}: role change from a reaction (or a click hit by a rate limit),
 * - {"op": "react", "panel_id"}: the bot adds the panel's emojis to its message once it is posted,
 * - {"op": "unreact", "channel", "message", "emoji", "user"}: removes a foreign reaction from a panel message.
 * Discord rate limits are retried after the time Discord asks for.
 */
final class RolePanelJob implements JobHandler
{
    public function __construct(private readonly RolePanelService $panels)
    {
    }

    public function handle(array $payload): void
    {
        $strings = static fn (mixed $list): array => array_values(array_filter(array_map('strval', is_array($list) ? $list : []), static fn (string $id): bool => preg_match('/^\d{17,20}$/', $id) === 1));

        try {
            switch ($payload['op'] ?? '') {
                case 'change':
                    $this->panels->applyQueued((int) ($payload['panel_id'] ?? 0), (string) ($payload['user'] ?? ''), $strings($payload['add'] ?? []), $strings($payload['remove'] ?? []));
                    break;
                case 'react':
                    if (!$this->panels->addReactions((int) ($payload['panel_id'] ?? 0))) {
                        throw new RetryLaterException('The role panel message is not posted yet.', 10);
                    }
                    break;
                case 'unreact':
                    $this->panels->removeReaction((string) ($payload['channel'] ?? ''), (string) ($payload['message'] ?? ''), (string) ($payload['emoji'] ?? ''), (string) ($payload['user'] ?? ''));
                    break;
                default:
                    throw new PermanentJobFailure('Unknown role panel job.');
            }
        } catch (DiscordRateLimited $limited) {
            throw new RetryLaterException('Discord rate limit.', max(1, (int) ceil($limited->retryAfter)));
        } catch (IntegrationException $exception) {
            $status = (int) $exception->httpStatus();
            if ($status >= 400 && $status < 500) {
                // Missing permissions, unknown member or role: retrying cannot help.
                throw new PermanentJobFailure($exception->getMessage(), 0, $exception);
            }

            throw $exception;
        }
    }
}
