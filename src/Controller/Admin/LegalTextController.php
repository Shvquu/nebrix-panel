<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Website\LegalPages;

/**
 * Admin → Configuration → Legal texts (/admin/legal): imprint, privacy
 * policy, terms and conditions, payment methods and the cancellation policy in Markdown (permission settings.general,
 * audit-logged). Saving an empty text removes the page again.
 */
final class LegalTextController extends Controller
{
    public function __construct(
        private readonly LegalPages $pages,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::SETTINGS_GENERAL);
        $texts = [];
        foreach (array_keys(LegalPages::PAGES) as $kind) {
            $text = $this->pages->text($kind);
            $texts[$kind] = [
                'title' => LegalPages::title($kind),
                'path' => LegalPages::path($kind),
                'text' => $text,
                'draft' => $text === '' ? match ($kind) {
                    'imprint' => $this->pages->imprintDraft(),
                    'payment' => $this->pages->paymentDraft(),
                    default => '',
                } : '',
                'updated_at' => $text !== '' ? $this->pages->updatedAt($kind) : null,
                'external_url' => $this->pages->externalUrl($kind),
            ];
        }

        return $this->render($request, 'admin/legal/index.twig', ['texts' => $texts, 'max_length' => LegalPages::MAX_LENGTH]);
    }

    public function update(Request $request, string $kind): Response
    {
        $this->authorize($request, Permission::SETTINGS_GENERAL);
        if (!LegalPages::isKind($kind)) {
            throw HttpException::notFound();
        }
        $data = $this->validate($request, ['text' => 'nullable|string|max:' . LegalPages::MAX_LENGTH], ['text' => LegalPages::title($kind)]);
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($data['text'] ?? '')));
        if (preg_match(LegalPages::DRAFT_PLACEHOLDER, $text) === 1) {
            $this->flash($request, 'error', 'Fill in or remove the parts in [brackets] of the suggestion first.');

            return $this->redirect('/admin/legal#legal-' . $kind);
        }
        if ($text === $this->pages->text($kind)) {
            $this->flash($request, 'success', 'Nothing changed.');

            return $this->redirect('/admin/legal#legal-' . $kind);
        }
        $this->settings->set(LegalPages::PAGES[$kind][1], $text, $this->user($request)->id);
        $this->audit($request, 'settings.legal_text_updated', 'settings', LegalPages::PAGES[$kind][1], ['length' => mb_strlen($text)]);
        $this->flash($request, 'success', $text === '' ? 'The text was removed; the page is no longer shown.' : 'Saved. The page is online.');

        return $this->redirect('/admin/legal#legal-' . $kind);
    }
}
