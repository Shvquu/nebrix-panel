<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Changelog\ChangelogEntries;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\Command\AccountCommand;
use Nebrix\Discord\Bot\CommandHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;
use Nebrix\Marketing\Markdown;

/** /changelog – the latest public changelog entries (everyone, ephemeral). */
final class ChangelogCommand implements CommandHandler
{
    private const LIMIT = 5;

    public function __construct(
        private readonly BotContext $context,
        private readonly ChangelogEntries $entries,
        private readonly NewsAnnouncer $news,
    ) {
    }

    /** Offered while the changelog is shown on the website or posted to Discord. */
    public function enabled(): bool
    {
        return $this->context->settings()->bool('changelog.enabled') || $this->context->settings()->bool('discord_announce.changelog_enabled');
    }

    public function definition(): array
    {
        return [
            'name' => 'changelog', 'type' => 1, 'dm_permission' => false,
            'description' => 'The latest changes and new features',
            'description_localizations' => ['de' => 'Die neuesten Änderungen und Funktionen'],
        ];
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        $language = $interaction->language();
        $entries = $this->entries->latest(self::LIMIT);
        if ($entries === []) {
            return InteractionResponse::message($this->context->t($language, 'There are no changelog entries yet.'));
        }
        $fields = [];
        foreach ($entries as $entry) {
            $version = trim((string) ($entry['version'] ?? ''));
            $category = (string) $entry['category'];
            $name = (NewsAnnouncer::CATEGORY_EMOJI[$category] ?? '•') . ' ' . ($version !== '' ? $version . ' · ' : '') . (string) $entry['title'];
            $fields[] = [
                'name' => mb_substr(BotContext::escape($name), 0, 256),
                'value' => StatusMessages::cut(
                    StatusMessages::timestamp((string) $entry['published_at'], 'd') . ' · ' . $this->context->t($language, ChangelogEntries::CATEGORIES[$category] ?? 'New') . "\n"
                    . BotContext::escape(Markdown::toPlainText((string) $entry['body'], 200)),
                    1024,
                ),
            ];
        }
        $components = $this->news->changelogPagePublic()
            ? [AccountCommand::linkRow($this->context->t($language, 'Full changelog'), $this->context->url('/changelog'))]
            : [];

        return InteractionResponse::embeds([[
            'title' => $this->context->t($language, 'Latest changes'),
            'color' => $this->context->color(),
            'fields' => $fields,
        ]], true, $components);
    }
}
