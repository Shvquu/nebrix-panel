<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Roles\RoleGuard;
use Nebrix\Discord\Roles\RolePanelService;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Security\ValidationException;
use Psr\Log\LoggerInterface;

/**
 * Admin → Discord → Role panels: panels with buttons, a select menu or
 * reactions that let members pick roles themselves. Saving checks every
 * role with Discord (exists, not managed, below the bot, no dangerous
 * permissions).
 */
final class DiscordRolePanelController extends Controller
{
    private const EMPTY_ROWS = 3;

    public function __construct(
        private readonly RolePanelService $panels,
        private readonly RoleGuard $guard,
        private readonly DiscordMessenger $messenger,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);

        return $this->render($request, 'admin/discord/role_panels/index.twig', [
            'panels' => $this->panels->all(),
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

        return $this->form($request, $this->panels->find($id) ?? throw HttpException::notFound());
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        try {
            $id = $this->panels->save(null, $this->input($request), $this->roleRows($request), $this->user($request)->id, $request->clientIp());
        } catch (ValidationException $exception) {
            throw new ValidationException($exception->errors(), $request->all());
        }
        $this->flash($request, 'success', 'Role panel saved. Post it to the channel when it is ready.');

        return $this->redirect('/admin/discord/role-panels/' . $id);
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->panels->find($id) ?? throw HttpException::notFound();
        try {
            $this->panels->save($id, $this->input($request), $this->roleRows($request), $this->user($request)->id, $request->clientIp());
        } catch (ValidationException $exception) {
            throw new ValidationException($exception->errors(), $request->all());
        }
        $this->flash($request, 'success', 'Role panel saved.');

        return $this->redirect('/admin/discord/role-panels/' . $id);
    }

    public function publish(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->panels->find($id) ?? throw HttpException::notFound();
        if (!$this->messenger->available()) {
            $this->flash($request, 'error', 'Enter the bot token and the server ID first.');

            return $this->redirect('/admin/discord/role-panels/' . $id);
        }
        $this->panels->publish($id, $this->user($request)->id, $request->clientIp());
        $this->flash($request, 'success', 'The panel message is being posted or updated.');

        return $this->redirect('/admin/discord/role-panels/' . $id);
    }

    public function delete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->panels->find($id) ?? throw HttpException::notFound();
        $this->panels->delete($id, $this->user($request)->id, $request->clientIp());
        $this->flash($request, 'success', 'Role panel deleted. Its message is removed from the channel.');

        return $this->redirect('/admin/discord/role-panels');
    }

    /**
     * @param array<string, mixed>|null $panel
     */
    private function form(Request $request, ?array $panel): Response
    {
        $guildRoles = null;
        $rolesError = null;
        if ($this->messenger->available()) {
            try {
                $guildRoles = $this->guard->refresh();
            } catch (IntegrationException $exception) {
                $this->logger->warning('Discord roles could not be loaded', ['error' => $exception->getMessage()]);
                $rolesError = mb_substr($exception->getMessage(), 0, 200);
            }
        }
        $rows = $panel !== null ? $this->panels->roles((int) $panel['id']) : [];
        $options = [];
        foreach ($guildRoles ?? [] as $role) {
            $options[$role['id']] = ['name' => $role['name'], 'safe' => $role['safe'], 'reason' => $role['reason']];
        }
        // Configured roles that are gone from the server stay visible.
        foreach ($rows as $row) {
            $options[(string) $row['role_id']] ??= ['name' => (string) $row['role_id'], 'safe' => false, 'reason' => 'unknown'];
        }
        for ($i = 0; $i < self::EMPTY_ROWS && count($rows) < RolePanelService::MAX_ROLES; $i++) {
            $rows[] = ['role_id' => '', 'label' => '', 'emoji' => '', 'description' => ''];
        }

        return $this->render($request, 'admin/discord/role_panels/form.twig', [
            'panel' => $panel,
            'rows' => $rows,
            'role_options' => $guildRoles !== null ? $options : null,
            'roles_error' => $rolesError,
            'message' => $panel !== null ? $this->panels->message((int) $panel['id']) : null,
            'available' => $this->messenger->available(),
            'modes' => ['buttons' => 'Buttons (one per role)', 'select' => 'Select menu', 'reactions' => 'Emoji reactions (needs the gateway)'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        return $this->validate($request, [
            'title' => 'required|string|max:100',
            'description' => 'nullable|string|max:2000',
            'channel_id' => 'required|string|max:20',
            'mode' => 'required|in:buttons,select,reactions',
            'max_roles' => 'nullable|string|max:3',
            'unique_mode' => 'bool',
        ], ['title' => 'Title', 'channel_id' => 'Channel ID']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function roleRows(Request $request): array
    {
        $rows = [];
        $input = $request->input('roles', []);
        foreach (is_array($input) ? array_slice($input, 0, 40) : [] as $row) {
            if (is_array($row)) {
                $rows[] = [
                    'role_id' => is_scalar($row['role_id'] ?? null) ? (string) $row['role_id'] : '',
                    'label' => is_scalar($row['label'] ?? null) ? (string) $row['label'] : '',
                    'emoji' => is_scalar($row['emoji'] ?? null) ? (string) $row['emoji'] : '',
                    'description' => is_scalar($row['description'] ?? null) ? (string) $row['description'] : '',
                ];
            }
        }

        return $rows;
    }
}
