<?php

declare(strict_types=1);

namespace Nebrix\Controller\Mcp;

use Nebrix\Api\ApiException;
use Nebrix\Api\ApiToken;
use Nebrix\Auth\User;
use Nebrix\Core\Config;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Mcp\McpServer;
use Nebrix\Settings\SettingsRepository;

/**
 * MCP endpoints (DOCUMENTATION/MCP.md): POST /mcp/read and /mcp/write.
 * Authenticated with an API token (Bearer) like the REST API; the route
 * group runs through the stateless API stack (API enabled, JSON body,
 * token, rate limit, maintenance mode).
 */
final class McpController extends Controller
{
    public function __construct(
        private readonly McpServer $server,
        private readonly SettingsRepository $settings,
        private readonly Config $config,
    ) {
    }

    public function read(Request $request): Response
    {
        return $this->handle($request, McpServer::MODE_READ);
    }

    public function write(Request $request): Response
    {
        return $this->handle($request, McpServer::MODE_WRITE);
    }

    /**
     * GET would open a server-sent event stream: this server sends no
     * messages of its own, so it is not offered (MCP Streamable HTTP).
     */
    public function stream(): Response
    {
        return Response::json(['error' => ['code' => 'method_not_allowed', 'message' => 'Send JSON-RPC messages with POST.']], 405)
            ->setHeader('Allow', 'POST');
    }

    private function handle(Request $request, string $mode): Response
    {
        if (!$this->settings->bool('api.mcp_enabled')) {
            throw new ApiException(404, 'mcp_disabled', 'The MCP server is not enabled on this installation.');
        }
        // DNS rebinding protection: browsers send an Origin header.
        $origin = $request->header('Origin');
        if ($origin !== null && $origin !== '' && !$this->sameOrigin($origin)) {
            throw new ApiException(403, 'origin_not_allowed', 'Requests from this origin are not allowed.');
        }
        $user = $request->attribute('user');
        $token = $request->attribute('api_token');
        if (!$user instanceof User || !$token instanceof ApiToken) {
            throw new ApiException(401, 'unauthenticated', 'A valid API token is required.');
        }
        $message = $request->attribute('json');
        if (!is_array($message)) {
            return $this->rpc(McpServer::error(null, -32700, 'Parse error: send one JSON-RPC message as application/json.'), 400);
        }

        $answer = $this->server->handle($message, $mode, $request, $user, $token);
        if ($answer === null) {
            return new Response('', 202);
        }

        return $this->rpc($answer, 200);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function rpc(array $answer, int $status): Response
    {
        $response = new Response((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $status);
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }

    private function sameOrigin(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        // Only the configured address: with DNS rebinding, the Host header is the attacker's name.
        $own = parse_url($this->config->string('app.url'), PHP_URL_HOST);

        return is_string($own) && strtolower($host) === strtolower($own);
    }
}
