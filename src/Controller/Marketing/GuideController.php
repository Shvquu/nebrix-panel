<?php

declare(strict_types=1);

namespace Nebrix\Controller\Marketing;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Http\SecurityHeaders;
use Nebrix\Marketing\HoloBlog;
use Nebrix\Marketing\Seo;
use Nebrix\Marketing\SiteContext;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;

/**
 * Guide page /ratgeber with the SEO articles of Holo AI (see HoloBlog).
 * Holo's script renders the list and the articles (?post=<slug>) in the
 * browser and sets title, description, canonical address and structured
 * data of an article itself.
 *
 * The Content Security Policy of this page additionally allows the script
 * origin (script and the report of the article address), article pictures
 * from any HTTPS host and nothing else: Holo's own inline styles are not
 * needed, the page ships its own stylesheet in the website design
 * (assets/css/holo-blog.css, linked with the id Holo checks before it
 * injects its styles).
 */
final class GuideController extends Controller
{
    public function __construct(
        private readonly HoloBlog $holo,
        private readonly SiteContext $site,
        private readonly Seo $seo,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
    ) {
    }

    public function index(Request $request): Response
    {
        if (!$this->holo->enabled()) {
            throw HttpException::notFound();
        }
        $title = $this->title();
        // An article (?post=…) is a page of its own for search engines; Holo sets its canonical address.
        $article = $request->query('post') !== null;

        $seo = $this->seo->page(HoloBlog::PATH, [
            $this->seo->breadcrumbs([[$this->translator->translate('Home'), '/'], [$title, HoloBlog::PATH]]),
        ], [
            'description' => $this->translator->translate('Guides, tips and background knowledge on servers, game servers and hosting from :brand.', ['brand' => $this->settings->string('general.company_name')]),
        ]);
        if ($article) {
            $seo['canonical'] = null;
            $seo['json_ld'] = null;
        }

        $response = $this->render($request, 'website/guide.twig', [
            'guide_title' => $title,
            'article' => $article,
            'holo_script' => $this->holo->scriptUrl(),
            'seo' => $seo,
        ] + $this->site->layout());

        $origin = $this->holo->origin();
        $response->setHeader('Content-Security-Policy', SecurityHeaders::contentSecurityPolicy([
            'script-src' => [$origin],
            'connect-src' => [$origin],
            'img-src' => ['https:'],
        ]));

        return $response;
    }

    /** Name of the page in navigation and heading. */
    public function title(): string
    {
        $label = $this->holo->label();

        return $label !== '' ? $label : $this->translator->translate('Guides');
    }
}
