<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Authorization\Permission;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Giveaways\GiveawayService;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\ValidationException;
use Nebrix\Settings\SettingsRepository;

/**
 * Admin → Discord → Giveaways: create, change (until it ended), end now,
 * cancel and reroll winners. Same service as the /giveaway command; every
 * change is in the audit log.
 */
final class DiscordGiveawayController extends Controller
{
    public function __construct(
        private readonly GiveawayService $giveaways,
        private readonly DiscordMessenger $messenger,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);

        return $this->render($request, 'admin/discord/giveaways/index.twig', [
            'giveaways' => $this->giveaways->all(),
            'available' => $this->messenger->available(),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);

        return $this->form($request, null);
    }

    public function show(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);

        return $this->form($request, $this->giveaways->find($id) ?? throw HttpException::notFound());
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $input = $this->input($request);
        try {
            $id = $this->giveaways->create($input, $this->user($request)->id, $request->clientIp());
        } catch (ValidationException $exception) {
            throw new ValidationException($exception->errors(), $request->all());
        }
        $this->flash($request, 'success', 'Giveaway saved.');

        return $this->redirect('/admin/discord/giveaways/' . $id);
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->giveaways->find($id) ?? throw HttpException::notFound();
        try {
            $this->giveaways->update($id, $this->input($request), $this->user($request)->id, $request->clientIp());
        } catch (ValidationException $exception) {
            throw new ValidationException($exception->errors(), $request->all());
        }
        $this->flash($request, 'success', 'Giveaway saved.');

        return $this->redirect('/admin/discord/giveaways/' . $id);
    }

    public function cancel(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->giveaways->find($id) ?? throw HttpException::notFound();
        if ($this->giveaways->cancel($id, $this->user($request)->id, $request->clientIp())) {
            $this->flash($request, 'success', 'Giveaway cancelled.');
        } else {
            $this->flash($request, 'error', 'Only giveaways that have not ended can be cancelled.');
        }

        return $this->redirect('/admin/discord/giveaways/' . $id);
    }

    public function end(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->giveaways->find($id) ?? throw HttpException::notFound();
        $winners = $this->giveaways->endNow($id, $this->user($request)->id, $request->clientIp());
        if ($winners === null) {
            $this->flash($request, 'error', 'Only running giveaways can be ended.');
        } elseif ($winners === []) {
            $this->flash($request, 'warning', 'The giveaway ended without valid entries.');
        } else {
            $this->flash($request, 'success', 'The giveaway ended and the winners were drawn.');
        }

        return $this->redirect('/admin/discord/giveaways/' . $id);
    }

    public function reroll(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->giveaways->find($id) ?? throw HttpException::notFound();
        $winner = trim($request->string('winner'));
        $winner = $this->giveaways->reroll($id, $winner !== '' ? $winner : null, $this->user($request)->id, $request->clientIp());
        if ($winner === null) {
            $this->flash($request, 'warning', 'There are no entries left to draw from.');
        } else {
            $this->flash($request, 'success', 'A new winner was drawn.');
        }

        return $this->redirect('/admin/discord/giveaways/' . $id);
    }

    /**
     * @param array<string, mixed>|null $giveaway
     */
    private function form(Request $request, ?array $giveaway): Response
    {
        $message = $giveaway !== null ? $this->messenger->row(GiveawayService::KIND, (string) $giveaway['id'], (string) $giveaway['channel_id']) : null;

        return $this->render($request, 'admin/discord/giveaways/form.twig', [
            'giveaway' => $giveaway,
            'editable' => $giveaway === null || in_array($giveaway['status'], ['scheduled', 'running'], true),
            'entries' => $giveaway !== null ? $this->giveaways->entriesCount((int) $giveaway['id']) : 0,
            'winners' => $giveaway !== null ? $this->giveaways->winners((int) $giveaway['id']) : [],
            'message' => $message,
            'available' => $this->messenger->available(),
            'default_channel' => $this->settings->string('discord.giveaway_channel_id'),
            'starts_at' => $giveaway !== null && $giveaway['starts_at'] !== null ? $this->toLocal((string) $giveaway['starts_at']) : '',
            'ends_at' => $giveaway !== null ? $this->toLocal((string) $giveaway['ends_at']) : '',
            'requirements' => ['none' => 'Everyone', 'linked' => 'Linked customer account', 'active_service' => 'Customer with an active service', 'role' => 'Discord role (ID below)'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        $data = $this->validate($request, [
            'title' => 'nullable|string|max:100',
            'prize' => 'required|string|max:200',
            'description' => 'nullable|string|max:1500',
            'channel_id' => 'required|string|max:20',
            'winners_count' => 'required|int|between:1,20',
            'starts_at' => 'nullable|string|max:20',
            'ends_at' => 'required|string|max:20',
            'requirement' => 'required|in:none,linked,active_service,role',
            'requirement_role_id' => 'nullable|string|max:20',
        ], ['prize' => 'Prize', 'channel_id' => 'Channel ID', 'winners_count' => 'Winners', 'ends_at' => 'End']);
        $start = trim((string) ($data['starts_at'] ?? ''));
        $end = $this->toUtc((string) $data['ends_at']);
        if ($end === null || ($start !== '' && $this->toUtc($start) === null)) {
            throw new ValidationException([$end === null ? 'ends_at' : 'starts_at' => ['Enter a valid date and time.']], $request->all());
        }

        return [
            'title' => (string) ($data['title'] ?? ''),
            'prize' => (string) $data['prize'],
            'description' => (string) ($data['description'] ?? ''),
            'channel_id' => (string) $data['channel_id'],
            'winners_count' => (int) $data['winners_count'],
            'starts_at' => $start !== '' ? $this->toUtc($start) : null,
            'ends_at' => $end,
            'requirement' => (string) $data['requirement'],
            'requirement_role_id' => (string) ($data['requirement_role_id'] ?? ''),
        ];
    }

    private function toUtc(string $local): ?string
    {
        try {
            $time = new DateTimeImmutable($local, $this->zone());
        } catch (\Exception) {
            return null;
        }

        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function toLocal(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($this->zone())->format('Y-m-d\TH:i');
    }

    private function zone(): DateTimeZone
    {
        try {
            return new DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }
}
