<?php

declare(strict_types=1);

namespace Nebrix\Mcp;

use Nebrix\Api\ApiScope;
use Nebrix\Api\OpenApi;

/**
 * The MCP tools: one tool per REST API endpoint (DOCUMENTATION/MCP.md),
 * generated from the endpoint table of OpenApi, so that a tool always
 * behaves exactly like its endpoint (same scopes, validation, limits and
 * audit log – McpServer calls the endpoint).
 *
 * Not offered: binary documents (PDF, XML) and the access data of services
 * (passwords would be sent to the AI provider).
 */
final class McpTools
{
    /** "METHOD path" => tool name; endpoints without a name are not offered. */
    private const NAMES = [
        'GET /me' => 'get_account',
        'GET /products' => 'list_products',
        'GET /products/{id}' => 'get_product',
        'GET /orders' => 'list_orders',
        'GET /orders/{id}' => 'get_order',
        'POST /orders' => 'place_order',
        'GET /services' => 'list_services',
        'GET /services/{id}' => 'get_service',
        'GET /services/{id}/status' => 'get_service_status',
        'GET /services/{id}/actions' => 'list_service_actions',
        'POST /services/{id}/actions/{action}' => 'run_service_action',
        'POST /services/{id}/cancel' => 'cancel_service',
        'POST /services/{id}/cancel/withdraw' => 'withdraw_service_cancellation',
        'GET /services/{id}/package' => 'list_package_options',
        'POST /services/{id}/package' => 'change_package',
        'POST /services/{id}/package/withdraw' => 'withdraw_package_change',
        'GET /invoices' => 'list_invoices',
        'GET /invoices/{id}' => 'get_invoice',
        'POST /invoices/{id}/pay' => 'pay_invoice',
        'GET /tickets' => 'list_tickets',
        'GET /tickets/{id}' => 'get_ticket',
        'POST /tickets' => 'open_ticket',
        'POST /tickets/{id}/replies' => 'reply_to_ticket',
        'POST /tickets/{id}/close' => 'close_ticket',
        'GET /admin/customers' => 'admin_list_customers',
        'GET /admin/customers/{id}' => 'admin_get_customer',
        'GET /admin/products' => 'admin_list_products',
        'GET /admin/orders' => 'admin_list_orders',
        'GET /admin/orders/{id}' => 'admin_get_order',
        'GET /admin/invoices' => 'admin_list_invoices',
        'GET /admin/invoices/{id}' => 'admin_get_invoice',
        'GET /admin/services' => 'admin_list_services',
        'GET /admin/services/{id}' => 'admin_get_service',
        'POST /admin/services/{id}/suspend' => 'admin_suspend_service',
        'POST /admin/services/{id}/unsuspend' => 'admin_unsuspend_service',
        'POST /admin/services/{id}/terminate' => 'admin_terminate_service',
        'POST /admin/services/{id}/retry' => 'admin_retry_service',
        'GET /admin/tickets' => 'admin_list_tickets',
        'GET /admin/tickets/{id}' => 'admin_get_ticket',
        'POST /admin/tickets/{id}/replies' => 'admin_reply_to_ticket',
    ];

    /** Endpoints deliberately not offered as tools (see the class comment). */
    public const EXCLUDED = [
        'GET /invoices/{id}/pdf',
        'GET /invoices/{id}/xml',
        'GET /services/{id}/credentials',
    ];

    /** Tools that cost money or change contracts (named in the confirmation). */
    private const COSTS_MONEY = ['place_order', 'pay_invoice', 'change_package'];

    /** Tools that remove or interrupt something. */
    private const DESTRUCTIVE = ['run_service_action', 'cancel_service', 'admin_suspend_service', 'admin_terminate_service'];

    /**
     * Read-only look-ups shown with the confirmation request of a write tool
     * (what will be ordered, paid or changed): tool => [method, path].
     */
    private const PREVIEW = [
        'place_order' => ['GET', '/products/{product_id}'],
        'pay_invoice' => ['GET', '/invoices/{id}'],
        'change_package' => ['GET', '/services/{id}/package'],
        'run_service_action' => ['GET', '/services/{id}/actions'],
        'cancel_service' => ['GET', '/services/{id}'],
        'admin_suspend_service' => ['GET', '/admin/services/{id}'],
        'admin_terminate_service' => ['GET', '/admin/services/{id}'],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $tools = null;

    /**
     * Every tool: name => definition.
     *
     * @return array<string, array{name: string, method: string, path: string, scope: string, summary: string, write: bool, money: bool, destructive: bool, path_params: list<string>, query: list<string>, body: array<string, mixed>, preview: array{0: string, 1: string}|null, input_schema: array<string, mixed>}>
     */
    public static function all(): array
    {
        if (self::$tools !== null) {
            return self::$tools;
        }
        $tools = [];
        foreach (OpenApi::endpoints() as $endpoint) {
            [$method, $path, $scope, $summary] = $endpoint;
            $name = self::NAMES[$method . ' ' . $path] ?? null;
            if ($name === null) {
                continue;
            }
            $body = $endpoint[5] ?? [];
            $query = $endpoint[6] ?? [];
            preg_match_all('/\{(\w+)\}/', $path, $matches);
            $write = $method !== 'GET';
            $tools[$name] = [
                'name' => $name,
                'method' => $method,
                'path' => $path,
                'scope' => $scope,
                'summary' => $summary,
                'write' => $write,
                'money' => in_array($name, self::COSTS_MONEY, true),
                'destructive' => in_array($name, self::DESTRUCTIVE, true),
                'path_params' => $matches[1],
                'query' => $query,
                'body' => $body,
                'preview' => self::PREVIEW[$name] ?? null,
                'input_schema' => self::inputSchema($matches[1], $query, $body, $write),
            ];
        }

        return self::$tools = $tools;
    }

    /**
     * Names of the endpoint table that are neither a tool nor excluded (a test keeps this empty).
     *
     * @return list<string>
     */
    public static function unmapped(): array
    {
        $missing = [];
        foreach (OpenApi::endpoints() as $endpoint) {
            $key = $endpoint[0] . ' ' . $endpoint[1];
            if (!isset(self::NAMES[$key]) && !in_array($key, self::EXCLUDED, true)) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * The tool as listed by tools/list.
     *
     * @param array<string, mixed> $tool
     * @return array<string, mixed>
     */
    public static function describe(array $tool): array
    {
        $description = (string) $tool['summary'] . '.';
        $description .= sprintf(' Calls %s /api/v1%s (scope %s).', $tool['method'], $tool['path'], $tool['scope']);
        if ($tool['write']) {
            $description .= ' Changes data: the first call only returns a summary and a confirmationToken; call the tool again with the same arguments and the confirmationToken (valid 10 minutes) after the user agreed.';
        }
        if ($tool['money']) {
            $description .= ' This can cost money.';
        }
        if (in_array('page', $tool['query'], true)) {
            $description .= ' Results are paginated (page, per_page ≤ 100).';
        }
        if (ApiScope::isAdmin((string) $tool['scope'])) {
            $description .= ' Staff only.';
        }

        return [
            'name' => $tool['name'],
            'title' => $tool['summary'],
            'description' => $description,
            'inputSchema' => $tool['input_schema'],
            'annotations' => [
                'title' => $tool['summary'],
                'readOnlyHint' => !$tool['write'],
                'destructiveHint' => $tool['destructive'],
                'idempotentHint' => !$tool['write'],
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * @param list<string> $pathParams
     * @param list<string> $query
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function inputSchema(array $pathParams, array $query, array $body, bool $write): array
    {
        $properties = [];
        $required = [];
        foreach ($pathParams as $name) {
            $properties[$name] = $name === 'action'
                ? ['type' => 'string', 'pattern' => '^[a-z0-9_]{1,30}$', 'description' => 'Key of the action (see list_service_actions).']
                : ['type' => 'integer', 'minimum' => 1, 'description' => 'ID'];
            $required[] = $name;
        }
        foreach ($query as $name) {
            $properties[$name] = in_array($name, ['page', 'per_page', 'user_id', 'customer_group_id', 'integration_id', 'assigned_to'], true)
                ? ['type' => 'integer', 'minimum' => 1]
                : ['type' => 'string'];
        }
        foreach (is_array($body['properties'] ?? null) ? $body['properties'] : [] as $name => $schema) {
            $properties[(string) $name] = $schema;
        }
        foreach (is_array($body['required'] ?? null) ? $body['required'] : [] as $name) {
            $required[] = (string) $name;
        }
        if ($write) {
            $properties['confirmationToken'] = ['type' => 'string', 'description' => 'Leave empty on the first call. After the user agreed to the summary, repeat the call with the same arguments and the confirmationToken returned by the first call.'];
        }
        $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
        if ($required !== []) {
            $schema['required'] = array_values(array_unique($required));
        }
        // Service actions take the values of their fields (see list_service_actions) as further arguments.
        $schema['additionalProperties'] = ($body['additionalProperties'] ?? false) === true;

        return $schema;
    }
}
