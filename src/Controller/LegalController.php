<?php

declare(strict_types=1);

namespace Nebrix\Controller;

use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Marketing\Markdown;
use Nebrix\Marketing\Seo;
use Nebrix\Marketing\SiteContext;
use Nebrix\View\Translator;
use Nebrix\Website\LegalPages;
use Twig\Markup;

/**
 * Public legal pages /impressum, /datenschutz, /agb, /zahlungsarten and /widerruf (see LegalPages).
 * They are available whenever a text is saved, also with the website
 * switched off: the imprint and privacy policy must always be reachable.
 */
final class LegalController extends Controller
{
    public function __construct(
        private readonly LegalPages $pages,
        private readonly SiteContext $site,
        private readonly Seo $seo,
        private readonly Translator $translator,
    ) {
    }

    public function imprint(Request $request): Response
    {
        return $this->legalPage($request, 'imprint');
    }

    public function privacy(Request $request): Response
    {
        return $this->legalPage($request, 'privacy');
    }

    public function terms(Request $request): Response
    {
        return $this->legalPage($request, 'terms');
    }

    public function payment(Request $request): Response
    {
        return $this->legalPage($request, 'payment');
    }

    public function withdrawal(Request $request): Response
    {
        return $this->legalPage($request, 'withdrawal');
    }

    private function legalPage(Request $request, string $kind): Response
    {
        $text = $this->pages->text($kind);
        if ($text === '') {
            throw HttpException::notFound();
        }
        $title = $this->translator->translate(LegalPages::title($kind));
        $path = LegalPages::path($kind);

        return $this->render($request, 'website/legal.twig', [
            'kind' => $kind,
            'page_title' => $title,
            'body' => new Markup(Markdown::toHtml($text, $this->seo->baseUrl()), 'UTF-8'),
            'updated_at' => $this->pages->updatedAt($kind),
            'seo' => $this->seo->page($path, [
                $this->seo->breadcrumbs([[$this->translator->translate('Home'), '/'], [$title, $path]]),
            ], ['description' => $title . ' – ' . $this->pages->companyName()]),
        ] + $this->site->layout());
    }
}
