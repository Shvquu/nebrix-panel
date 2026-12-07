<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Discord\Announce\AnnounceChannels;
use Nebrix\Discord\Announce\Announcements;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\ValidationException;
use Nebrix\Security\Validator;
use Nebrix\Settings\SettingsRepository;

/**
 * Admin → Discord → Announcements (permission discord.manage): write an
 * announcement (channel, title, text, colour, one role to mention), preview
 * it and post it; posted announcements can be edited in place or deleted.
 * Every change is audit-logged.
 */
final class DiscordAnnouncementController extends Controller
{
    private const SNOWFLAKE = '/^\d{17,20}$/';

    public function __construct(
        private readonly Announcements $announcements,
        private readonly AnnounceChannels $channels,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);

        return $this->screen($request, null, [
            'channel' => $this->channels->channel(AnnounceChannels::ANNOUNCEMENT) ?? 'custom',
            'custom_channel' => '',
            'title' => '',
            'body' => '',
            'color' => '',
            'role_id' => $this->channels->role(AnnounceChannels::ANNOUNCEMENT) ?? '',
        ], null);
    }

    public function edit(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $announcement = $this->announcements->find($id) ?? throw HttpException::notFound();
        $configured = array_key_exists((string) $announcement['channel_id'], $this->channelOptions());

        return $this->screen($request, $announcement, [
            'channel' => $configured ? (string) $announcement['channel_id'] : 'custom',
            'custom_channel' => $configured ? '' : (string) $announcement['channel_id'],
            'title' => (string) $announcement['title'],
            'body' => (string) $announcement['body'],
            'color' => $announcement['color'] !== null ? sprintf('#%06X', (int) $announcement['color']) : '',
            'role_id' => (string) ($announcement['role_id'] ?? ''),
        ], null);
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $data = $this->input($request);
        if ($request->string('action') === 'preview') {
            return $this->screen($request, null, $this->formValues($request), $this->announcements->message($data));
        }
        $id = $this->announcements->save(null, $data, $this->user($request)->id);
        $this->audit($request, 'discord.announcement_posted', 'discord_announcement', $id, ['channel' => $data['channel_id'], 'role' => $data['role_id'], 'title' => $data['title']]);
        $this->flash($request, 'success', 'The announcement is being posted to Discord.');

        return $this->redirect('/admin/discord/announcements');
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $announcement = $this->announcements->find($id) ?? throw HttpException::notFound();
        $data = $this->input($request);
        if ($request->string('action') === 'preview') {
            return $this->screen($request, $announcement, $this->formValues($request), $this->announcements->message($data));
        }
        $this->announcements->save($id, $data, $this->user($request)->id);
        $this->audit($request, 'discord.announcement_updated', 'discord_announcement', $id, ['channel' => $data['channel_id'], 'role' => $data['role_id'], 'title' => $data['title']]);
        $this->flash($request, 'success', 'The announcement is being updated in Discord.');

        return $this->redirect('/admin/discord/announcements');
    }

    public function delete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $announcement = $this->announcements->find($id) ?? throw HttpException::notFound();
        $this->announcements->delete($id);
        $this->audit($request, 'discord.announcement_deleted', 'discord_announcement', $id, ['channel' => $announcement['channel_id'], 'title' => $announcement['title']]);
        $this->flash($request, 'success', 'The announcement is being removed from Discord.');

        return $this->redirect('/admin/discord/announcements');
    }

    /**
     * The list with the form (new announcement or the edited one) and an optional preview.
     *
     * @param array<string, mixed>|null $announcement
     * @param array<string, string> $form
     * @param array<string, mixed>|null $preview the Discord message
     */
    private function screen(Request $request, ?array $announcement, array $form, ?array $preview): Response
    {
        $page = $this->page($request);
        $list = $this->announcements->all($page);
        $embed = $preview['embeds'][0] ?? null;

        return $this->render($request, 'admin/discord/announcements.twig', [
            'announcements' => $list['rows'],
            'total' => $list['total'],
            'page' => $page,
            'per_page' => 25,
            'announcement' => $announcement,
            'form' => $form,
            'channel_options' => $this->channelOptions() + ['custom' => 'Other channel (enter the ID)'],
            'channel_names' => $this->channelOptions(),
            'preview' => is_array($embed) ? [
                'title' => (string) ($embed['title'] ?? ''),
                'description' => (string) ($embed['description'] ?? ''),
                'color' => sprintf('#%06X', (int) ($embed['color'] ?? 0)),
                'mention' => (string) ($preview['content'] ?? ''),
            ] : null,
            'bot_ready' => $this->channels->botReady(),
        ]);
    }

    /**
     * The configured channels (channel ID => label).
     *
     * @return array<string, string>
     */
    private function channelOptions(): array
    {
        $options = [];
        foreach ([
            AnnounceChannels::ANNOUNCEMENT => 'Announcements channel',
            AnnounceChannels::BLOG => 'Blog channel',
            AnnounceChannels::CHANGELOG => 'Changelog channel',
            AnnounceChannels::STATUS_BOARD => 'Status channel',
        ] as $kind => $label) {
            $channel = $this->channels->channel($kind);
            if ($channel !== null && !isset($options[$channel])) {
                $options[$channel] = $label;
            }
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function formValues(Request $request): array
    {
        $values = [];
        foreach (['channel', 'custom_channel', 'title', 'body', 'color', 'role_id'] as $field) {
            $values[$field] = $request->string($field);
        }

        return $values;
    }

    /**
     * @return array{channel_id: string, title: string, body: string, color: ?int, role_id: ?string}
     */
    private function input(Request $request): array
    {
        $data = $this->validate($request, [
            'channel' => 'required|string|max:20',
            'custom_channel' => 'nullable|string|max:20',
            'title' => 'required|string|max:' . Announcements::TITLE_MAX,
            'body' => 'required|string|max:' . Announcements::TEXT_MAX,
            'color' => 'nullable|string|regex:/^#?[0-9a-fA-F]{6}$/',
            'role_id' => 'nullable|string|regex:/^(\d{17,20})?$/',
        ], ['custom_channel' => 'Channel ID', 'body' => 'Text', 'color' => 'Colour', 'role_id' => 'Role to mention']);
        $fail = static fn (string $field, string $message): ValidationException => new ValidationException([$field => [$message]], Validator::safeInput($request->all()));

        if (!$this->channels->botReady()) {
            throw $fail('channel', 'Enter the bot token and the server ID in the settings first.');
        }
        $channel = $data['channel'] === 'custom' ? trim((string) $data['custom_channel']) : (string) $data['channel'];
        if (preg_match(self::SNOWFLAKE, $channel) !== 1) {
            throw $fail($data['channel'] === 'custom' ? 'custom_channel' : 'channel', 'Enter a valid channel ID (17 to 20 digits).');
        }
        $role = is_string($data['role_id']) && $data['role_id'] !== '' ? $data['role_id'] : null;
        if ($role !== null && $role === $this->settings->string('discord.guild_id')) {
            throw $fail('role_id', 'The @everyone role cannot be mentioned.');
        }
        $color = is_string($data['color']) && $data['color'] !== '' ? (int) hexdec(ltrim($data['color'], '#')) : null;

        return [
            'channel_id' => $channel,
            'title' => trim((string) $data['title']),
            'body' => trim((string) $data['body']),
            'color' => $color,
            'role_id' => $role,
        ];
    }
}
