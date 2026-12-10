<?php

declare(strict_types=1);

namespace Nebrix\Controller;

use Nebrix\Api\ApiReference;
use Nebrix\Api\ApiScope;
use Nebrix\Core\Config;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Settings\SettingsRepository;

/**
 * Public developer documentation (DOCUMENTATION/API.md): the API reference
 * page, the AI & MCP guide, llms.txt / llms-full.txt and the skill file for
 * AI assistants. Only available while the REST API is enabled.
 */
final class DeveloperController extends Controller
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Config $config,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->assertEnabled();
        $base = $this->base();
        $groups = ApiReference::groups();
        foreach ($groups as &$group) {
            foreach ($group['endpoints'] as &$endpoint) {
                $endpoint['curl'] = ApiReference::curl($endpoint, $base);
            }
            unset($endpoint);
        }
        unset($group);
        $admin = [];
        foreach (ApiScope::admin() as $scope => [$description]) {
            $admin[$scope] = $description;
        }
        $slug = ApiReference::slug($this->name());

        $response = $this->render($request, 'developers/index.twig', [
            'base' => $base,
            'groups' => $groups,
            'endpoint_count' => array_sum(array_map(static fn (array $g): int => count($g['endpoints']), $groups)),
            'customer_scopes' => ApiScope::customer(),
            'admin_scopes' => $admin,
            'mcp_enabled' => $this->settings->bool('api.mcp_enabled'),
            'customer_tokens' => $this->settings->bool('api.customer_tokens'),
            'rate_limit' => $this->settings->int('api.rate_limit'),
            'slug' => $slug,
        ]);
        $response->setHeader('Cache-Control', 'no-cache');

        return $response;
    }

    /** Short index for AI tools (https://llmstxt.org). */
    public function llms(): Response
    {
        $this->assertEnabled();

        return $this->text(ApiReference::llms($this->base(), $this->name(), false, $this->settings->bool('api.mcp_enabled')), 'text/plain');
    }

    /** Every endpoint with its parameters in one file. */
    public function llmsFull(): Response
    {
        $this->assertEnabled();

        return $this->text(ApiReference::llms($this->base(), $this->name(), true, $this->settings->bool('api.mcp_enabled')), 'text/plain');
    }

    /** SKILL.md for Claude Code and other assistants that read skill files. */
    public function skill(): Response
    {
        $this->assertEnabled();
        $name = $this->name();
        $response = $this->text(ApiReference::skill($this->base(), $name, ApiReference::slug($name), $this->settings->bool('api.mcp_enabled')), 'text/markdown');
        $response->setHeader('Content-Disposition', 'attachment; filename="SKILL.md"');

        return $response;
    }

    private function text(string $body, string $type): Response
    {
        $response = new Response($body, 200);
        $response->setHeader('Content-Type', $type . '; charset=utf-8');
        $response->setHeader('Cache-Control', 'public, max-age=300');
        $response->setHeader('X-Robots-Tag', 'noindex');

        return $response;
    }

    private function assertEnabled(): void
    {
        if (!$this->settings->bool('api.enabled')) {
            throw HttpException::notFound();
        }
    }

    private function base(): string
    {
        return rtrim($this->config->string('app.url'), '/');
    }

    private function name(): string
    {
        $name = trim($this->settings->string('general.company_name'));

        return $name !== '' ? $name : 'Nebrix';
    }
}
