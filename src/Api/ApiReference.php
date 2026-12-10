<?php

declare(strict_types=1);

namespace Nebrix\Api;

use Nebrix\Mcp\McpTools;

/**
 * The API reference for people and AI tools (DOCUMENTATION/API.md): the
 * developer page, llms.txt, llms-full.txt and the skill file. Everything is
 * generated from the endpoint table of OpenApi, so the documentation always
 * matches the routes (a test keeps that table in sync with the router).
 */
final class ApiReference
{
    /** Group key => title (order of the page). */
    public const GROUPS = [
        'account' => 'Account',
        'products' => 'Products',
        'orders' => 'Orders',
        'services' => 'Services',
        'invoices' => 'Invoices',
        'tickets' => 'Tickets',
        'admin/customers' => 'Admin: customers',
        'admin/products' => 'Admin: products',
        'admin/orders' => 'Admin: orders',
        'admin/invoices' => 'Admin: invoices',
        'admin/services' => 'Admin: services',
        'admin/tickets' => 'Admin: tickets',
    ];

    /** Example values of the curl examples. */
    private const EXAMPLE_PATH = ['id' => '1', 'action' => 'restart'];

    /**
     * Endpoint groups of the page: key => [title, admin, endpoints].
     *
     * @return array<string, array{key: string, title: string, admin: bool, endpoints: list<array<string, mixed>>}>
     */
    public static function groups(): array
    {
        $tools = [];
        foreach (McpTools::all() as $tool) {
            $tools[$tool['method'] . ' ' . $tool['path']] = $tool['name'];
        }
        $groups = [];
        foreach (self::GROUPS as $key => $title) {
            $groups[$key] = ['key' => $key, 'title' => $title, 'admin' => str_starts_with($key, 'admin/'), 'endpoints' => []];
        }
        foreach (OpenApi::endpoints() as $endpoint) {
            [$method, $path, $scope, $summary] = $endpoint;
            $segments = explode('/', trim($path, '/'));
            $key = $segments[0] === 'me' ? 'account' : ($segments[0] === 'admin' ? 'admin/' . ($segments[1] ?? '') : $segments[0]);
            $groups[$key] ??= ['key' => $key, 'title' => ucfirst(str_replace('/', ': ', $key)), 'admin' => $segments[0] === 'admin', 'endpoints' => []];
            $body = $endpoint[5] ?? [];
            preg_match_all('/\{(\w+)\}/', $path, $matches);
            $fields = [];
            $required = is_array($body['required'] ?? null) ? $body['required'] : [];
            foreach (is_array($body['properties'] ?? null) ? $body['properties'] : [] as $name => $schema) {
                $fields[] = [
                    'name' => (string) $name,
                    'type' => self::type(is_array($schema) ? $schema : []),
                    'required' => in_array($name, $required, true),
                    'description' => is_array($schema) ? (string) ($schema['description'] ?? '') : '',
                ];
            }
            $groups[$key]['endpoints'][] = [
                'id' => strtolower($method) . '-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-'),
                'method' => $method,
                'path' => '/api/v1' . $path,
                'scope' => $scope,
                'summary' => $summary,
                'admin' => ApiScope::isAdmin($scope),
                'permissions' => ApiScope::permissionsFor($scope),
                'tool' => $tools[$method . ' ' . $path] ?? null,
                'write' => $method !== 'GET',
                'status' => OpenApi::successStatus($method, $path),
                'path_params' => $matches[1],
                'query' => $endpoint[6] ?? [],
                'fields' => $fields,
                'more_fields' => ($body['additionalProperties'] ?? false) === true,
                'body_description' => (string) ($body['description'] ?? ''),
            ];
        }

        return array_filter($groups, static fn (array $group): bool => $group['endpoints'] !== []);
    }

    /**
     * curl example of an endpoint (the token comes from $NEBRIX_API_KEY).
     *
     * @param array<string, mixed> $endpoint
     */
    public static function curl(array $endpoint, string $base): string
    {
        $path = (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => self::EXAMPLE_PATH[$m[1]] ?? '1', (string) $endpoint['path']);
        if (!$endpoint['write']) {
            return sprintf("curl %s%s \\\n  -H \"Authorization: Bearer \$NEBRIX_API_KEY\"", $base, $path);
        }
        $body = [];
        foreach ($endpoint['fields'] as $field) {
            if ($field['required']) {
                $body[$field['name']] = self::example($field);
            }
        }
        $json = $body === [] ? '{}' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return sprintf("curl -X POST %s%s \\\n  -H \"Authorization: Bearer \$NEBRIX_API_KEY\" \\\n  -H \"Content-Type: application/json\" \\\n  -H \"Idempotency-Key: \$(uuidgen)\" \\\n  -d '%s'", $base, $path, $json);
    }

    /**
     * llms.txt (short index) or llms-full.txt (every endpoint with its fields).
     */
    public static function llms(string $base, string $name, bool $full, bool $mcpEnabled): string
    {
        $lines = [
            '# ' . $name . ' API',
            '',
            '> Token-authenticated JSON API of ' . $name . ' (customer account: products, orders, services, invoices, tickets; staff: customers, orders, invoices, services, tickets).',
            '',
            '- Base URL: ' . $base . '/api/v1',
            '- Authentication: header `Authorization: Bearer <token>`; customers create tokens under ' . $base . '/account/api-tokens and choose scopes.',
            '- Amounts are integers in cents with a `currency`; timestamps ISO 8601 (UTC). Lists: `page`, `per_page` (≤ 100), answer `{"data": [...], "meta": {...}}`.',
            '- Errors: `{"error": {"code": "...", "message": "..."}}` with the HTTP status (401, 403, 404, 409, 422, 429).',
            '- POST requests accept an `Idempotency-Key` header (8–128 characters): repeats return the first answer.',
            '- Never call endpoints that cost money (orders, payments, package changes) without the explicit agreement of the user.',
            '',
            '## Documentation',
            '',
            '- [Developer documentation](' . $base . '/developers): introduction, authentication, AI tools and every endpoint',
            '- [OpenAPI 3.1](' . $base . '/api/v1/openapi.json): complete machine-readable description',
            '- [OpenAPI read-only](' . $base . '/api/v1/openapi-read.json): GET endpoints only, without access data',
        ];
        if (!$full) {
            $lines[] = '- [Full reference for LLMs](' . $base . '/llms-full.txt): every endpoint with parameters in one file';
        }
        if ($mcpEnabled) {
            $lines[] = '';
            $lines[] = '## MCP';
            $lines[] = '';
            $lines[] = '- Read-only tools: ' . $base . '/mcp/read (Streamable HTTP, same Bearer token)';
            $lines[] = '- All tools: ' . $base . '/mcp/write (write tools return a summary and a confirmationToken first; repeat the call with it only after the user agreed)';
        }
        $lines[] = '';
        $lines[] = '## Endpoints';
        foreach (self::groups() as $group) {
            $lines[] = '';
            $lines[] = '### ' . $group['title'];
            $lines[] = '';
            foreach ($group['endpoints'] as $endpoint) {
                if (!$full) {
                    $lines[] = sprintf('- `%s %s` – %s (scope `%s`)', $endpoint['method'], $endpoint['path'], $endpoint['summary'], $endpoint['scope']);
                    continue;
                }
                $lines[] = sprintf('#### %s %s', $endpoint['method'], $endpoint['path']);
                $lines[] = '';
                $lines[] = $endpoint['summary'] . '.';
                $lines[] = '';
                $lines[] = sprintf('- Scope: `%s`%s', $endpoint['scope'], $endpoint['permissions'] !== [] ? ' (staff permissions: `' . implode('`, `', $endpoint['permissions']) . '`)' : '');
                $lines[] = '- Success: HTTP ' . $endpoint['status'];
                if ($endpoint['query'] !== []) {
                    $lines[] = '- Query parameters: `' . implode('`, `', $endpoint['query']) . '`';
                }
                if ($endpoint['body_description'] !== '') {
                    $lines[] = '- Body: ' . $endpoint['body_description'];
                }
                foreach ($endpoint['fields'] as $field) {
                    $lines[] = sprintf('- Body field `%s` (%s%s)%s', $field['name'], $field['type'], $field['required'] ? ', required' : '', $field['description'] !== '' ? ': ' . $field['description'] : '');
                }
                if ($endpoint['tool'] !== null && $mcpEnabled) {
                    $lines[] = '- MCP tool: `' . $endpoint['tool'] . '`';
                }
                $lines[] = '';
                $lines[] = '```bash';
                $lines[] = self::curl($endpoint, $base);
                $lines[] = '```';
                $lines[] = '';
            }
        }

        return rtrim(implode("\n", $lines)) . "\n";
    }

    /**
     * Agent skill (SKILL.md) for Claude Code and other assistants that
     * read skill files.
     */
    public static function skill(string $base, string $name, string $slug, bool $mcpEnabled): string
    {
        $lines = [
            '---',
            'name: ' . $slug . '-api',
            'description: Use the ' . $name . ' REST API (' . $base . ') to read and manage the customer account – products, orders, services (servers, game servers, webspace), invoices and support tickets. Use when the user asks about their ' . $name . ' services, invoices or tickets.',
            '---',
            '',
            '# ' . $name . ' API',
            '',
            'Base URL: `' . $base . '/api/v1`. Every request sends the token from the environment variable `NEBRIX_API_KEY`:',
            '',
            '```bash',
            'curl ' . $base . '/api/v1/me -H "Authorization: Bearer $NEBRIX_API_KEY"',
            '```',
            '',
            '## Rules',
            '',
            '- Never print, log or store the token.',
            '- Read before you change: look the resource up with GET first.',
            '- Ask the user before every POST request and show what it will do. Orders (`POST /orders`), payments (`POST /invoices/{id}/pay`) and package changes (`POST /services/{id}/package`) cost money; cancellations and service actions (reinstall, power) can interrupt services.',
            '- Send an `Idempotency-Key` header (e.g. `$(uuidgen)`) with every POST request, and reuse it when retrying the same request.',
            '- Amounts are integers in cents (`1999` = 19.99) with a `currency`. Lists are paginated: `?page=2&per_page=100`.',
            '- Errors: `{"error": {"code", "message"}}`; 422 carries `error.fields`. On 429 wait for `Retry-After` seconds.',
            '- The token only works for the scopes it was created with; a 403 `insufficient_scope` means the user has to create a token with that scope under ' . $base . '/account/api-tokens.',
            '',
            '## Reference',
            '',
            '- Full reference for LLMs: ' . $base . '/llms-full.txt',
            '- OpenAPI: ' . $base . '/api/v1/openapi.json (read-only subset: ' . $base . '/api/v1/openapi-read.json)',
        ];
        if ($mcpEnabled) {
            $lines[] = '- MCP server: ' . $base . '/mcp/read (read-only) and ' . $base . '/mcp/write – prefer it when it is connected.';
        }
        $lines[] = '';
        $lines[] = '## Endpoints';
        foreach (self::groups() as $group) {
            $lines[] = '';
            $lines[] = '### ' . $group['title'];
            $lines[] = '';
            foreach ($group['endpoints'] as $endpoint) {
                $fields = array_map(static fn (array $f): string => $f['name'] . ($f['required'] ? '*' : ''), $endpoint['fields']);
                $lines[] = sprintf(
                    '- `%s %s` – %s%s%s',
                    $endpoint['method'],
                    $endpoint['path'],
                    $endpoint['summary'],
                    $endpoint['query'] !== [] ? '; query: ' . implode(', ', $endpoint['query']) : '',
                    $fields !== [] ? '; body: ' . implode(', ', $fields) : '',
                );
            }
        }
        $lines[] = '';
        $lines[] = '(* = required)';

        return implode("\n", $lines) . "\n";
    }

    /**
     * A short, lower-case name for configuration keys ("nebrix").
     */
    public static function slug(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

        return $slug !== '' && strlen($slug) <= 30 ? $slug : 'nebrix';
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function type(array $schema): string
    {
        $type = $schema['type'] ?? 'string';
        $type = is_array($type) ? implode('|', $type) : (string) $type;
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $type .= ' (' . implode(', ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $schema['enum'])) . ')';
        }
        if (isset($schema['format']) && is_string($schema['format'])) {
            $type .= ', ' . $schema['format'];
        }

        return $type;
    }

    /**
     * @param array{name: string, type: string, required: bool, description: string} $field
     */
    private static function example(array $field): mixed
    {
        if (preg_match('/\(([^,)]+)/', $field['type'], $enum) === 1) {
            return $enum[1];
        }

        return match (true) {
            str_starts_with($field['type'], 'integer') => 1,
            str_starts_with($field['type'], 'boolean') => true,
            str_starts_with($field['type'], 'object') => new \stdClass(),
            $field['name'] === 'gateway' => 'credit',
            default => '…',
        };
    }
}
