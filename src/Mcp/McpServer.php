<?php

declare(strict_types=1);

namespace Nebrix\Mcp;

use Nebrix\Api\ApiScope;
use Nebrix\Api\ApiToken;
use Nebrix\Auth\User;
use Nebrix\Authorization\Gate;
use Nebrix\Core\Container;
use Nebrix\Http\HttpKernel;
use Nebrix\Http\Request;
use Nebrix\Settings\SettingsRepository;

/**
 * Model Context Protocol server (JSON-RPC 2.0 over the "Streamable HTTP"
 * transport, answered with plain JSON – DOCUMENTATION/MCP.md).
 *
 * Two endpoints: /mcp/read offers the read tools only, /mcp/write also the
 * write tools. Tools are the REST API endpoints the API token may use
 * (scopes, staff permissions); a tool call is executed as an internal
 * request to its endpoint with the same token, so every check, limit and
 * audit entry of the REST API applies. Write tools need a second call with
 * a confirmation token (Confirmations).
 */
final class McpServer
{
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public const MODE_READ = 'read';
    public const MODE_WRITE = 'write';

    /** Longest tool answer passed to the AI (characters). */
    private const MAX_TEXT = 100000;

    public function __construct(
        private readonly Container $container,
        private readonly Gate $gate,
        private readonly Confirmations $confirmations,
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Handles one JSON-RPC message; null for notifications and responses
     * (answered with 202 by the controller).
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public function handle(array $message, string $mode, Request $request, User $user, ApiToken $token): ?array
    {
        $id = $message['id'] ?? null;
        $hasId = array_key_exists('id', $message);
        if (($message['jsonrpc'] ?? null) !== '2.0' || ($hasId && !is_string($id) && !is_int($id))) {
            return self::error(null, -32600, 'Invalid request: a JSON-RPC 2.0 message is expected.');
        }
        $method = $message['method'] ?? null;
        if (!is_string($method)) {
            // A response of the client (e.g. to a ping) – nothing to answer.
            return $hasId && (array_key_exists('result', $message) || array_key_exists('error', $message)) ? null : self::error($hasId ? $id : null, -32600, 'Invalid request: "method" is missing.');
        }
        if (!$hasId) {
            return null; // notifications (notifications/initialized, notifications/cancelled …)
        }
        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return self::error($id, -32602, 'Invalid params: "params" must be an object.');
        }

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params, $mode)),
            'ping' => self::result($id, new \stdClass()),
            'tools/list' => self::result($id, ['tools' => array_map(McpTools::describe(...), array_values($this->available($mode, $user, $token)))]),
            'tools/call' => $this->call($id, $params, $mode, $request, $user, $token),
            'resources/list' => self::result($id, ['resources' => []]),
            'resources/templates/list' => self::result($id, ['resourceTemplates' => []]),
            'prompts/list' => self::result($id, ['prompts' => []]),
            default => self::error($id, -32601, 'Method not found: ' . mb_substr($method, 0, 100)),
        };
    }

    /**
     * Tools of the endpoint the token may use.
     *
     * @return array<string, array<string, mixed>>
     */
    public function available(string $mode, User $user, ApiToken $token): array
    {
        $tools = [];
        foreach (McpTools::all() as $name => $tool) {
            if ($tool['write'] && $mode !== self::MODE_WRITE) {
                continue;
            }
            if (!$token->hasScope($tool['scope'])) {
                continue;
            }
            $permissions = ApiScope::permissionsFor($tool['scope']);
            if ($permissions !== [] && array_filter($permissions, fn (string $permission): bool => !$this->gate->allows($user, $permission)) !== []) {
                continue;
            }
            $tools[$name] = $tool;
        }

        return $tools;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params, string $mode): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $name = trim($this->settings->string('general.company_name')) !== '' ? trim($this->settings->string('general.company_name')) : 'Nebrix';

        return [
            'protocolVersion' => is_string($requested) && in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'nebrix-' . $mode, 'title' => $name . ' MCP (' . $mode . ')', 'version' => '1.0.0'],
            'instructions' => $mode === self::MODE_WRITE
                ? 'Tools of the ' . $name . ' customer account (REST API). Amounts are integers in cents. Write tools change the account and can cost money: their first call returns a summary and a confirmationToken – show the summary to the user and repeat the call with the confirmationToken only after the user agreed.'
                : 'Read-only tools of the ' . $name . ' customer account (REST API). Amounts are integers in cents; lists are paginated.',
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(int|string $id, array $params, string $mode, Request $request, User $user, ApiToken $token): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments)))) {
            return self::error($id, -32602, 'Invalid params: "name" and an object "arguments" are expected.');
        }
        $tool = $this->available($mode, $user, $token)[$name] ?? null;
        if ($tool === null) {
            $known = McpTools::all()[$name] ?? null;
            $reason = $known === null ? 'Unknown tool: ' . mb_substr($name, 0, 100)
                : ($known['write'] && $mode !== self::MODE_WRITE ? 'This tool changes data: use the /mcp/write endpoint.' : 'The API token lacks the scope ' . $known['scope'] . ' for this tool.');

            return self::error($id, -32602, $reason);
        }

        $confirmation = $arguments['confirmationToken'] ?? null;
        unset($arguments['confirmationToken']);
        try {
            [$path, $query, $body] = $this->split($tool, $arguments);
        } catch (\InvalidArgumentException $exception) {
            return self::error($id, -32602, 'Invalid params: ' . $exception->getMessage());
        }

        if (!$tool['write']) {
            return self::result($id, $this->toolResult($this->invoke($request, 'GET', $path, $query, null, null)));
        }
        if (!is_string($confirmation) || $confirmation === '') {
            return self::result($id, $this->confirmationRequest($tool, $arguments, $request, $token));
        }
        $refusal = $this->confirmations->refusal($confirmation, $token->id, $name, $arguments);
        if ($refusal !== null) {
            return self::result($id, self::text($refusal, true));
        }

        return self::result($id, $this->toolResult($this->invoke($request, (string) $tool['method'], $path, [], $body, Confirmations::idempotencyKey($confirmation))));
    }

    /**
     * Path, query and body of a tool call (arguments checked against the tool).
     *
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $arguments
     * @return array{0: string, 1: array<string, string>, 2: array<string, mixed>}
     */
    private function split(array $tool, array $arguments): array
    {
        $path = (string) $tool['path'];
        foreach ($tool['path_params'] as $param) {
            $value = $arguments[$param] ?? null;
            unset($arguments[$param]);
            $valid = $param === 'action'
                ? is_string($value) && preg_match('/^[a-z0-9_]{1,30}$/', $value) === 1
                : (is_int($value) && $value > 0) || (is_string($value) && preg_match('/^[1-9]\d{0,17}$/', $value) === 1);
            if (!$valid) {
                throw new \InvalidArgumentException(sprintf('"%s" is missing or invalid.', $param));
            }
            $path = str_replace('{' . $param . '}', (string) $value, $path);
        }
        $query = [];
        foreach ($tool['query'] as $param) {
            if (!array_key_exists($param, $arguments)) {
                continue;
            }
            $value = $arguments[$param];
            unset($arguments[$param]);
            if ($value === null) {
                continue;
            }
            if (!is_scalar($value)) {
                throw new \InvalidArgumentException(sprintf('"%s" must be a string or a number.', $param));
            }
            $query[$param] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }
        if (!$tool['write'] && $arguments !== []) {
            throw new \InvalidArgumentException('Unknown argument "' . mb_substr((string) array_key_first($arguments), 0, 50) . '".');
        }
        $allowed = is_array($tool['body']['properties'] ?? null) ? array_keys($tool['body']['properties']) : [];
        if (($tool['body']['additionalProperties'] ?? false) !== true) {
            foreach (array_keys($arguments) as $key) {
                if (!in_array($key, $allowed, true)) {
                    throw new \InvalidArgumentException('Unknown argument "' . mb_substr((string) $key, 0, 50) . '".');
                }
            }
        }

        return [$path, $query, $arguments];
    }

    /**
     * First call of a write tool: what would happen, and the confirmation token.
     *
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function confirmationRequest(array $tool, array $arguments, Request $request, ApiToken $token): array
    {
        $summary = [
            'confirmation_required' => true,
            'action' => $tool['summary'],
            'request' => $tool['method'] . ' /api/v1' . $tool['path'],
            'arguments' => $arguments === [] ? new \stdClass() : $arguments,
            'costs_money' => $tool['money'],
            'confirmationToken' => $this->confirmations->issue($token->id, (string) $tool['name'], $arguments),
            'expires_in_seconds' => Confirmations::TTL,
            'next_step' => 'Show this summary to the user. Only after the user agreed, call ' . $tool['name'] . ' again with exactly the same arguments plus this confirmationToken.',
        ];
        // What is ordered, paid or changed (a read-only look-up with the same token).
        if ($tool['preview'] !== null) {
            [$method, $path] = $tool['preview'];
            $resolved = preg_replace_callback('/\{(\w+)\}/', static function (array $match) use ($arguments): string {
                $value = $arguments[$match[1]] ?? null;

                return is_int($value) || (is_string($value) && preg_match('/^[1-9]\d{0,17}$/', $value) === 1) ? (string) $value : '';
            }, $path);
            if (is_string($resolved) && !str_contains($resolved, '//') && !str_ends_with($resolved, '/')) {
                $lookup = $this->invoke($request, $method, $resolved, [], null, null);
                if ($lookup['status'] < 400 && is_array($lookup['json'])) {
                    $summary['current'] = $lookup['json']['data'] ?? $lookup['json'];
                }
            }
        }

        return self::text((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), false);
    }

    /**
     * Calls a REST API endpoint with the caller's token (internal request).
     *
     * @param array<string, string> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, json: mixed, body: string}
     */
    private function invoke(Request $request, string $method, string $path, array $query, ?array $body, ?string $idempotencyKey): array
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REMOTE_ADDR' => $request->clientIp(),
            'HTTP_AUTHORIZATION' => (string) $request->header('Authorization'),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => mb_substr('MCP; ' . $request->userAgent(), 0, 255),
            'HTTP_HOST' => (string) ($request->header('Host') ?? ''),
            'HTTPS' => $request->isSecure() ? 'on' : 'off',
        ];
        $content = '';
        if ($method !== 'GET') {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = $body === null || $body === [] ? '{}' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($idempotencyKey !== null) {
                $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;
            }
        }
        $internal = new Request($method, '/api/v1' . $path, $query, [], [], [], $server, $content);
        // Marks the audit entries of the endpoint ("via": "mcp").
        $internal->setAttribute('mcp', true);
        $response = $this->container->get(HttpKernel::class)->handle($internal);
        $text = $response->body();

        return ['status' => $response->status(), 'json' => json_decode($text, true), 'body' => $text];
    }

    /**
     * @param array{status: int, json: mixed, body: string} $response
     * @return array<string, mixed>
     */
    private function toolResult(array $response): array
    {
        $json = $response['json'];
        if ($response['status'] >= 400) {
            $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : ['code' => 'http_' . $response['status'], 'message' => 'The request failed.'];

            return self::text((string) json_encode(['status' => $response['status'], 'error' => $error], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);
        }
        $result = self::text(is_array($json) ? (string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $response['body'], false);
        if (is_array($json) && !array_is_list($json) && strlen($result['content'][0]['text']) < self::MAX_TEXT) {
            $result['structuredContent'] = $json;
        }

        return $result;
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private static function text(string $text, bool $isError): array
    {
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT) . "\n… (truncated – use page and per_page for smaller results)";
        }

        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
    }

    /**
     * @param array<string, mixed>|\stdClass $result
     * @return array<string, mixed>
     */
    private static function result(int|string $id, array|\stdClass $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
