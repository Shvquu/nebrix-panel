<?php

declare(strict_types=1);

namespace Nebrix\Controller\Marketing;

use Nebrix\Changelog\ChangelogEntries;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Marketing\Markdown;
use Nebrix\Marketing\Seo;
use Nebrix\Marketing\SiteContext;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;
use Twig\Markup;

/**
 * Public changelog /changelog (paginated, newest first). Drafts and
 * scheduled entries (publication date in the future) are not public; the
 * text is rendered with the safe Markdown renderer of the blog (HTML is
 * shown as text).
 */
final class ChangelogController extends Controller
{
    public function __construct(
        private readonly ChangelogEntries $entries,
        private readonly SiteContext $site,
        private readonly Seo $seo,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
    ) {
    }

    public function index(Request $request): Response
    {
        if (!$this->site->websiteEnabled() || !$this->settings->bool('changelog.enabled')) {
            throw HttpException::notFound();
        }
        $page = $this->page($request);
        $perPage = max(1, $this->settings->int('changelog.per_page'));
        $result = $this->entries->publicPage($page, $perPage);
        if ($page > 1 && $result['rows'] === []) {
            throw HttpException::notFound();
        }
        $base = $this->seo->baseUrl();
        $entries = array_map(static fn (array $entry): array => $entry + [
            'html' => new Markup(Markdown::toHtml((string) $entry['body'], $base), 'UTF-8'),
        ], $result['rows']);
        $path = '/changelog' . ($page > 1 ? '?page=' . $page : '');

        return $this->render($request, 'website/changelog/index.twig', [
            'entries' => $entries,
            'categories' => ChangelogEntries::CATEGORIES,
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / $perPage)),
            'seo' => $this->seo->page($path, [
                $this->seo->breadcrumbs([[$this->translator->translate('Home'), '/'], [$this->translator->translate('Changelog'), '/changelog']]),
            ], ['description' => $this->translator->translate('New features, improvements and fixes of :brand.', ['brand' => $this->settings->string('general.company_name')])]),
        ] + $this->site->layout());
    }
}
