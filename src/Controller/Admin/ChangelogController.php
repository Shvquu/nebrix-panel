<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Changelog\ChangelogEntries;
use Nebrix\Discord\Announce\AnnounceChannels;
use Nebrix\Discord\Announce\NewsAnnouncer;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\ValidationException;
use Nebrix\Security\Validator;
use Nebrix\Settings\SettingsRepository;

/**
 * Changelog entries (Marketing → Changelog). Viewing needs content.view,
 * changes content.manage (like the blog); changes are audit-logged. A
 * publication date in the future schedules an entry. Public entries are
 * posted to Discord when that is switched on.
 */
final class ChangelogController extends Controller
{
    public function __construct(
        private readonly ChangelogEntries $entries,
        private readonly NewsAnnouncer $discord,
        private readonly AnnounceChannels $channels,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function index(Request $request): Response
    {
        $page = $this->page($request);
        $result = $this->entries->all($page);
        foreach ($result['rows'] as $key => $entry) {
            $result['rows'][$key]['public'] = $this->entries->isPublic($entry);
        }

        return $this->render($request, 'admin/changelog/index.twig', [
            'entries' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'per_page' => 25,
            'categories' => ChangelogEntries::CATEGORIES,
            'changelog_enabled' => $this->settings->bool('changelog.enabled'),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize($request, Permission::CONTENT_MANAGE);

        return $this->form($request, null);
    }

    public function edit(Request $request, int $id): Response
    {
        return $this->form($request, $this->entries->find($id) ?? throw HttpException::notFound());
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::CONTENT_MANAGE);
        $data = $this->input($request);
        $id = $this->entries->save(null, $data, $this->user($request)->id);
        $this->audit($request, 'changelog.created', 'changelog_entry', $id, ['status' => $data['status'], 'published_at' => $data['published_at']]);
        $this->discord->syncChangelogEntrySafely($id);
        $this->flash($request, 'success', 'Changelog entry saved.');

        return $this->redirect('/admin/changelog/' . $id);
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::CONTENT_MANAGE);
        $this->entries->find($id) ?? throw HttpException::notFound();
        $data = $this->input($request);
        $this->entries->save($id, $data, $this->user($request)->id);
        $this->audit($request, 'changelog.updated', 'changelog_entry', $id, ['status' => $data['status'], 'published_at' => $data['published_at']]);
        $this->discord->syncChangelogEntrySafely($id);
        $this->flash($request, 'success', 'Changelog entry saved.');

        return $this->redirect('/admin/changelog/' . $id);
    }

    public function delete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::CONTENT_MANAGE);
        $entry = $this->entries->find($id) ?? throw HttpException::notFound();
        $this->entries->delete($id);
        $this->audit($request, 'changelog.deleted', 'changelog_entry', $id, ['title' => $entry['title']]);
        $this->discord->syncChangelogEntrySafely($id);
        $this->flash($request, 'success', 'Changelog entry deleted.');

        return $this->redirect('/admin/changelog');
    }

    /**
     * @param array<string, mixed>|null $entry
     */
    private function form(Request $request, ?array $entry): Response
    {
        return $this->render($request, 'admin/changelog/form.twig', [
            'entry' => $entry,
            'published_at' => $entry !== null && $entry['published_at'] !== null ? $this->toLocal((string) $entry['published_at']) : '',
            'state' => $entry === null ? null : ($this->entries->isPublic($entry) ? 'public' : ($entry['status'] === ChangelogEntries::PUBLISHED ? 'scheduled' : 'draft')),
            'categories' => ChangelogEntries::CATEGORIES,
            'discord' => $entry !== null ? $this->channels->message(AnnounceChannels::CHANGELOG, (string) $entry['id']) : null,
            'discord_enabled' => $this->channels->enabled(AnnounceChannels::CHANGELOG),
            'changelog_enabled' => $this->settings->bool('changelog.enabled'),
        ]);
    }

    /**
     * @return array{version: ?string, title: string, body: string, category: string, status: string, published_at: ?string}
     */
    private function input(Request $request): array
    {
        $data = $this->validate($request, [
            'version' => 'nullable|string|max:40',
            'title' => 'required|string|max:150',
            'body' => 'required|string|max:20000',
            'category' => 'required|in:' . implode(',', array_keys(ChangelogEntries::CATEGORIES)),
            'status' => 'required|in:' . ChangelogEntries::DRAFT . ',' . ChangelogEntries::PUBLISHED,
            'published_at' => 'nullable|string|max:20|regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/',
        ], ['body' => 'Text', 'published_at' => 'Publication date']);

        $publishedAt = null;
        if (is_string($data['published_at']) && $data['published_at'] !== '') {
            $publishedAt = $this->toUtc($data['published_at']) ?? throw new ValidationException(['published_at' => ['Enter a valid date and time.']], Validator::safeInput($request->all()));
        }
        $version = is_string($data['version']) ? trim($data['version']) : '';

        return [
            'version' => $version !== '' ? $version : null,
            'title' => trim((string) $data['title']),
            'body' => (string) $data['body'],
            'category' => (string) $data['category'],
            'status' => (string) $data['status'],
            'published_at' => $publishedAt,
        ];
    }

    private function toUtc(string $local): ?string
    {
        try {
            $time = new \DateTimeImmutable($local, $this->zone());
        } catch (\Exception) {
            return null;
        }

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function toLocal(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($this->zone())->format('Y-m-d\TH:i');
    }

    private function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
