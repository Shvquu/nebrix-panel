<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Api\ApiReference;
use Nebrix\Api\OpenApi;
use Nebrix\Core\Config;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Developer documentation: /developers, llms.txt, llms-full.txt, the skill
 * file and openapi-read.json.
 */
final class DeveloperDocsTest extends FeatureTestCase
{
    private SettingsRepository $settings;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('api.enabled', true);
        $this->base = rtrim($this->app->container()->get(Config::class)->string('app.url'), '/');
    }

    private function fetch(string $uri): Response
    {
        return $this->app->handle(Request::create('GET', $uri, [], [], ['REMOTE_ADDR' => $this->clientIp, 'HTTP_HOST' => 'localhost']));
    }

    public function testEverythingIsHiddenWhileTheApiIsDisabled(): void
    {
        $this->settings->set('api.enabled', false);
        foreach (['/developers', '/llms.txt', '/llms-full.txt', '/developers/skill.md'] as $uri) {
            self::assertSame(404, $this->fetch($uri)->status(), $uri);
        }
    }

    public function testThePageDocumentsEveryEndpoint(): void
    {
        $response = $this->get('/developers');
        self::assertSame(200, $response->status());
        $html = $response->body();
        foreach (ApiReference::groups() as $group) {
            foreach ($group['endpoints'] as $endpoint) {
                self::assertStringContainsString('id="' . $endpoint['id'] . '"', $html);
                self::assertStringContainsString(htmlspecialchars((string) $endpoint['path']), $html);
            }
        }
        self::assertSame(count(OpenApi::endpoints()), array_sum(array_map(static fn (array $g): int => count($g['endpoints']), ApiReference::groups())));
        self::assertStringContainsString($this->base . '/api/v1/me', $html, 'curl examples use the configured address.');
        self::assertStringContainsString('id="dev-search"', $html);
        // Strict CSP: no inline scripts or styles.
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/', $html);
        self::assertDoesNotMatchRegularExpression('/\sstyle="/', $html);

        // MCP guide only while the MCP server is enabled.
        self::assertStringNotContainsString('/mcp/write', $html);
        $this->settings->set('api.mcp_enabled', true);
        $html = $this->get('/developers')->body();
        self::assertStringContainsString($this->base . '/mcp/read', $html);
        self::assertStringContainsString('claude mcp add --transport http', $html);
        self::assertStringContainsString('bearer_token_env_var = "NEBRIX_API_KEY"', $html);
        self::assertStringContainsString('<code>place_order</code>', $html);
    }

    public function testTheTokenPageLinksTheDocumentation(): void
    {
        $this->actingAs($this->createUser());
        self::assertStringContainsString('href="/developers"', $this->get('/account/api-tokens')->body());
    }

    public function testFilesForAiTools(): void
    {
        $short = $this->fetch('/llms.txt');
        self::assertSame(200, $short->status());
        self::assertStringStartsWith('text/plain', (string) $short->header('Content-Type'));
        self::assertStringContainsString($this->base . '/llms-full.txt', $short->body());
        self::assertStringContainsString('`POST /api/v1/orders`', $short->body());
        self::assertStringNotContainsString('/mcp/read', $short->body());

        $this->settings->set('api.mcp_enabled', true);
        $full = $this->fetch('/llms-full.txt')->body();
        self::assertStringContainsString('#### POST /api/v1/services/{id}/actions/{action}', $full);
        self::assertStringContainsString('curl -X POST ' . $this->base . '/api/v1/services/1/actions/restart', $full);
        self::assertStringContainsString('MCP tool: `place_order`', $full);
        self::assertStringContainsString($this->base . '/mcp/write', $full);

        $skill = $this->fetch('/developers/skill.md');
        self::assertSame('attachment; filename="SKILL.md"', $skill->header('Content-Disposition'));
        self::assertMatchesRegularExpression('/\A---\nname: [a-z0-9-]+-api\ndescription: .+\n---\n/', $skill->body());
        self::assertStringContainsString('Ask the user before every POST request', $skill->body());
    }

    public function testReadOnlyOpenApiDocument(): void
    {
        $response = $this->fetch('/api/v1/openapi-read.json');
        self::assertSame(200, $response->status());
        $document = json_decode($response->body(), true);
        self::assertIsArray($document);
        self::assertSame('3.1.0', $document['openapi']);
        self::assertArrayNotHasKey('/api/v1/services/{id}/credentials', $document['paths']);
        self::assertArrayHasKey('/api/v1/services/{id}', $document['paths']);
        foreach ($document['paths'] as $path => $operations) {
            self::assertSame(['get'], array_keys($operations), $path);
        }
    }

    public function testCurlExamples(): void
    {
        $order = null;
        foreach (ApiReference::groups()['orders']['endpoints'] as $endpoint) {
            if ($endpoint['method'] === 'POST') {
                $order = $endpoint;
            }
        }
        self::assertNotNull($order);
        $curl = ApiReference::curl($order, 'https://panel.example');
        self::assertStringContainsString("-d '{\"product_id\":1,\"accept_terms\":true}'", $curl);
        self::assertStringContainsString('Idempotency-Key', $curl);
        self::assertSame('nebrix', ApiReference::slug('Nebrix'));
        self::assertSame('red-host', ApiReference::slug('RED-Host'));
        self::assertSame('nebrix', ApiReference::slug('–'));
    }
}
