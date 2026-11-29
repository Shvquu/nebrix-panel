<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Ai\AiException;
use Nebrix\Ai\TextGenerator;
use Nebrix\Ai\TextTemplates;
use Nebrix\Ai\UsageLog;
use Nebrix\Authorization\Permission;
use Nebrix\Core\Config;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Marketing\Markdown as MarketingMarkdown;
use Nebrix\Repository\ProductRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Support\Markdown as HelpMarkdown;
use Nebrix\View\Translator;

/**
 * AI text studio for staff (permission ai.use, checked by the route): a page
 * to draft texts with a template, and the JSON endpoints used by the studio
 * and the "Create with AI" buttons of the content forms.
 *
 * Nothing is stored or published here: the endpoint only returns the draft;
 * the staff member reviews it and saves the form. Generated Markdown is
 * previewed only through the panel's escaping Markdown renderers.
 */
final class AiTextController extends Controller
{
    private const MAX_PREVIEW = 100000;

    public function __construct(
        private readonly TextGenerator $generator,
        private readonly UsageLog $usage,
        private readonly ProductRepository $products,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
        private readonly Config $config,
    ) {
    }

    public function studio(Request $request): Response
    {
        $user = $this->user($request);
        $selected = $request->query('template');
        $mayConfigure = $this->can($request, Permission::SETTINGS_BRANDING);

        $products = [];
        if ($this->can($request, Permission::PRODUCTS_VIEW)) {
            foreach ($this->products->all() as $product) {
                $products[(string) $product['id']] = (string) $product['name'];
            }
        }
        $templates = [];
        foreach (TextTemplates::all() as $key => $template) {
            $templates[$key] = $template['label'];
        }

        return $this->render($request, 'admin/ai/studio.twig', [
            'enabled' => $this->generator->enabled(),
            'switched_on' => $this->settings->bool('ai.enabled'),
            'templates' => $templates,
            'hints' => array_map(static fn (array $template): string => $template['hint'], TextTemplates::all()),
            'selected' => is_string($selected) && TextTemplates::exists($selected) ? $selected : 'blog_post',
            'products' => $products,
            'summary' => $this->usage->summary($mayConfigure ? null : $user->id),
            'budget' => $this->generator->dailyBudget(),
            'hourly_limit' => $this->generator->hourlyLimit(),
            'model' => $this->generator->model(),
            'may_configure' => $mayConfigure,
        ]);
    }

    /** Drafts a text (JSON). */
    public function generate(Request $request): Response
    {
        $user = $this->user($request);
        if ($request->string('product_id') !== '' && !$this->can($request, Permission::PRODUCTS_VIEW)) {
            return $this->error('You are not allowed to use product data.', 'forbidden', 403);
        }

        try {
            $result = $this->generator->generate($user, $request->all());
        } catch (AiException $exception) {
            if (!in_array($exception->reason, ['disabled', 'invalid_input', 'rate_limited', 'budget'], true)) {
                $this->audit($request, 'ai.text_failed', 'ai_text', null, ['template' => $request->string('template'), 'reason' => $exception->reason]);
            }

            return $this->error($exception->getMessage(), $exception->reason, $exception->httpStatus(), $exception->params);
        }
        $this->audit($request, 'ai.text_generated', 'ai_text', null, ['template' => $result['template']]);

        $definition = TextTemplates::get($result['template']);
        $fields = [];
        foreach ($result['fields'] as $name => $value) {
            $field = $definition['fields'][$name];
            $markdown = $field['type'] === 'markdown';
            $fields[] = [
                'name' => $name,
                'label' => $this->translator->translate($field['label']),
                'value' => $value,
                'multiline' => !in_array($field['type'], ['line', 'summary'], true),
                'markdown' => $markdown,
                'max' => $field['max'],
                'preview' => $markdown ? $this->markdown($definition['preview'], $value) : null,
            ];
        }
        $label = fn (string $name): string => '"' . $this->translator->translate($definition['fields'][$name]['label'] ?? $name) . '"';
        $notices = [];
        foreach ($result['notices'] as $notice) {
            $notices[] = $this->translator->translate($notice['message'], ['fields' => implode(', ', array_map($label, $notice['fields']))]);
        }

        return Response::json([
            'ok' => true,
            'template' => $result['template'],
            'fields' => $fields,
            'notices' => $notices,
            'usage' => ['input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens']],
        ]);
    }

    /** Renders an edited Markdown draft with the safe renderer of its template (JSON, no API call). */
    public function preview(Request $request): Response
    {
        $template = $request->string('template');
        $text = $request->input('text');
        if (!TextTemplates::exists($template) || !is_string($text) || mb_strlen($text) > self::MAX_PREVIEW) {
            return $this->error('The preview could not be created.', 'invalid_input', 422);
        }

        return Response::json(['ok' => true, 'html' => $this->markdown(TextTemplates::get($template)['preview'], $text)]);
    }

    /** HTML of the escaping Markdown renderer that shows this kind of text on the site (null: shown as plain text). */
    private function markdown(string $renderer, string $text): ?string
    {
        return match ($renderer) {
            'help' => HelpMarkdown::render($text),
            'marketing' => MarketingMarkdown::toHtml($text, rtrim($this->config->string('app.url'), '/')),
            default => null,
        };
    }

    /**
     * @param array<string, string|int> $params
     */
    private function error(string $message, string $code, int $status, array $params = []): Response
    {
        return Response::json(['ok' => false, 'code' => $code, 'error' => $this->translator->translate($message, $params)], $status);
    }
}
