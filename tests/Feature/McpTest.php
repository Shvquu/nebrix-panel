<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Api\ApiScope;
use Nebrix\Api\ApiTokenService;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Billing\CreditService;
use Nebrix\Core\Config;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Mcp\Confirmations;
use Nebrix\Mcp\McpTools;
use Nebrix\Repository\ProductRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * MCP server (DOCUMENTATION/MCP.md): JSON-RPC handling, tool lists per
 * endpoint and token, read calls, the confirmation of write tools and the
 * request checks.
 */
final class McpTest extends FeatureTestCase
{
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('api.enabled', true);
        $this->settings->set('api.mcp_enabled', true);
    }

    /**
     * @param list<string> $scopes
     */
    private function token(User $user, array $scopes): string
    {
        return $this->app->container()->get(ApiTokenService::class)->create($user, 'AI', $scopes, 30, [], '127.0.0.1')['secret'];
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, string> $server
     */
    private function mcp(string $endpoint, ?string $token, array $message, array $server = []): Response
    {
        $server += ['REMOTE_ADDR' => $this->clientIp, 'HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'claude-code'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        return $this->app->handle(Request::create('POST', '/mcp/' . $endpoint, [], [], $server, json_encode($message, JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(string $endpoint, string $token, string $tool, array $arguments = [], int $id = 1): array
    {
        $response = $this->mcp($endpoint, $token, ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]]);
        self::assertSame(200, $response->status(), $response->body());

        return $this->json($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->body(), true);
        self::assertIsArray($decoded, 'Not JSON: ' . $response->body());

        return $decoded;
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function payload(array $answer): array
    {
        self::assertArrayHasKey('result', $answer, (string) json_encode($answer));
        $decoded = json_decode((string) $answer['result']['content'][0]['text'], true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $endpoint, string $token): array
    {
        $answer = $this->json($this->mcp($endpoint, $token, ['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list']));

        return array_column($answer['result']['tools'], 'name');
    }

    private function product(): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'teamspeak', 'name' => 'TS 32', 'slug' => 'ts-' . bin2hex(random_bytes(3)), 'price' => 500, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => ['slots' => 32],
        ]);
    }

    // ------------------------------------------------------------------

    public function testEveryApiEndpointIsAToolOrDeliberatelyExcluded(): void
    {
        self::assertSame([], McpTools::unmapped());
        $names = array_keys(McpTools::all());
        self::assertNotContains('get_service_credentials', $names, 'Access data never goes to the AI provider.');
        foreach (McpTools::all() as $tool) {
            self::assertMatchesRegularExpression('/^[a-z_]{3,64}$/', $tool['name']);
            self::assertSame('object', $tool['input_schema']['type']);
            self::assertSame($tool['method'] !== 'GET', array_key_exists('confirmationToken', (array) $tool['input_schema']['properties']));
        }
    }

    public function testInitializePingAndNotifications(): void
    {
        $token = $this->token($this->createUser(), [ApiScope::ACCOUNT_READ]);
        $answer = $this->json($this->mcp('read', $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]));
        self::assertSame('2025-03-26', $answer['result']['protocolVersion']);
        self::assertSame('nebrix-read', $answer['result']['serverInfo']['name']);
        self::assertArrayHasKey('tools', $answer['result']['capabilities']);

        $unknown = $this->json($this->mcp('read', $token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]));
        self::assertSame('2025-06-18', $unknown['result']['protocolVersion']);

        $notification = $this->mcp('read', $token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        self::assertSame(202, $notification->status());
        self::assertSame('', $notification->body());

        self::assertSame([], $this->json($this->mcp('read', $token, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping']))['result']);
        self::assertSame(-32601, $this->json($this->mcp('read', $token, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'sampling/createMessage']))['error']['code']);
        self::assertSame(-32600, $this->json($this->mcp('read', $token, ['id' => 5, 'method' => 'ping']))['error']['code']);
        $clientAnswer = $this->mcp('read', $token, ['jsonrpc' => '2.0', 'id' => 6, 'result' => []]);
        self::assertSame(202, $clientAnswer->status(), 'Answers of the client are accepted.');
        self::assertSame([], $clientAnswer->cookies(), 'Stateless, no session.');
    }

    public function testToolListsFollowTheEndpointAndTheTokenScopes(): void
    {
        $customer = $this->createUser();
        $readOnly = $this->token($customer, [ApiScope::ACCOUNT_READ, ApiScope::SERVICES_READ]);
        self::assertSame(['get_account', 'list_services', 'get_service', 'get_service_status', 'list_service_actions', 'list_package_options'], $this->toolNames('write', $readOnly));

        $manage = $this->token($customer, [ApiScope::SERVICES_READ, ApiScope::SERVICES_MANAGE, ApiScope::SERVICES_CREDENTIALS]);
        $read = $this->toolNames('read', $manage);
        $write = $this->toolNames('write', $manage);
        self::assertNotContains('cancel_service', $read, '/mcp/read offers no write tools.');
        self::assertContains('cancel_service', $write);
        self::assertContains('run_service_action', $write);
        self::assertSame([], array_filter($write, static fn (string $name): bool => str_contains($name, 'credential')));

        $tools = $this->json($this->mcp('write', $manage, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']))['result']['tools'];
        $cancel = $tools[array_search('cancel_service', array_column($tools, 'name'), true)];
        self::assertFalse($cancel['annotations']['readOnlyHint']);
        self::assertTrue($cancel['annotations']['destructiveHint']);
        self::assertStringContainsString('confirmationToken', $cancel['description']);
        self::assertSame(['id'], $cancel['inputSchema']['required']);

        // Admin scopes additionally need the staff permission.
        $staff = $this->createUser(Role::SUPPORT);
        $staffToken = $this->token($staff, [ApiScope::ADMIN_TICKETS_READ, ApiScope::ADMIN_CUSTOMERS_READ]);
        $names = $this->toolNames('read', $staffToken);
        self::assertContains('admin_list_tickets', $names);
        $admin = $this->createUser(Role::ADMIN);
        self::assertContains('admin_list_customers', $this->toolNames('read', $this->token($admin, [ApiScope::ADMIN_CUSTOMERS_READ])));
    }

    public function testReadToolsCallTheApiWithTheSameToken(): void
    {
        $customer = $this->createUser();
        $other = $this->createUser();
        $token = $this->token($customer, [ApiScope::ACCOUNT_READ, ApiScope::SERVICES_READ]);
        $foreign = $this->db->insert('nx_services', [
            'user_id' => $other->id, 'category' => 'teamspeak', 'name' => 'Foreign', 'status' => 'active', 'billing_cycle' => 'monthly',
            'recurring_amount' => 300, 'currency' => 'EUR', 'next_due_at' => '2026-12-01 00:00:00', 'config' => '{}', 'remote' => '{}',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);

        $account = $this->call('read', $token, 'get_account');
        self::assertFalse($account['result']['isError']);
        self::assertSame($customer->email, $this->payload($account)['data']['email']);
        self::assertSame($customer->email, $account['result']['structuredContent']['data']['email']);

        $denied = $this->call('read', $token, 'get_service', ['id' => $foreign]);
        self::assertTrue($denied['result']['isError'], 'Foreign services stay hidden.');
        self::assertSame(404, $this->payload($denied)['status']);

        self::assertSame(-32602, $this->call('read', $token, 'get_service', [])['error']['code'], 'Missing ID.');
        self::assertSame(-32602, $this->call('read', $token, 'get_service', ['id' => '1 OR 1=1'])['error']['code']);
        self::assertSame(-32602, $this->call('read', $token, 'get_account', ['debug' => true])['error']['code'], 'Unknown arguments are refused.');
        self::assertSame(-32602, $this->call('read', $token, 'list_invoices')['error']['code'], 'Scope missing.');
        self::assertSame(-32602, $this->call('read', $token, 'get_service_credentials', ['id' => 1])['error']['code']);
        self::assertSame(-32602, $this->call('read', $token, 'open_ticket', ['subject' => 'x'])['error']['code'], 'Write tools need /mcp/write.');
    }

    public function testWriteToolsNeedAConfirmationThatMatchesTheArguments(): void
    {
        $customer = $this->createUser();
        $this->app->container()->get(CreditService::class)->adjust($customer->id, 2000, 'test');
        $token = $this->token($customer, [ApiScope::PRODUCTS_READ, ApiScope::ORDERS_CREATE, ApiScope::ORDERS_READ]);
        $productId = $this->product();
        $arguments = ['product_id' => $productId, 'accept_terms' => true, 'options' => ['server_name' => 'Clan']];
        $orders = fn (): int => (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]);

        $first = $this->call('write', $token, 'place_order', $arguments);
        $summary = $this->payload($first);
        self::assertFalse($first['result']['isError']);
        self::assertTrue($summary['confirmation_required']);
        self::assertTrue($summary['costs_money']);
        self::assertSame('TS 32', $summary['current']['name'], 'The summary shows what would be ordered.');
        self::assertSame(0, $orders(), 'The first call changes nothing.');
        $confirmation = (string) $summary['confirmationToken'];

        $changed = $this->call('write', $token, 'place_order', ['options' => ['server_name' => 'Other']] + $arguments + ['confirmationToken' => $confirmation]);
        self::assertTrue($changed['result']['isError'], 'Other arguments than confirmed.');
        self::assertSame(0, $orders());
        $forged = $this->call('write', $token, 'place_order', $arguments + ['confirmationToken' => substr($confirmation, 0, -2) . 'xx']);
        self::assertTrue($forged['result']['isError']);
        $otherTool = $this->call('write', $token, 'open_ticket', ['subject' => 'Hi', 'message' => 'Hello', 'confirmationToken' => $confirmation]);
        self::assertSame(-32602, $otherTool['error']['code'] ?? null, 'Scope missing for tickets.');

        $placed = $this->call('write', $token, 'place_order', $arguments + ['confirmationToken' => $confirmation]);
        self::assertFalse($placed['result']['isError'], (string) json_encode($placed));
        self::assertSame(1, $orders());
        $again = $this->call('write', $token, 'place_order', $arguments + ['confirmationToken' => $confirmation]);
        self::assertSame($this->payload($placed), $this->payload($again), 'A repeated confirmation replays the answer.');
        self::assertSame(1, $orders(), 'A confirmation is used once.');

        // Another token of the same user cannot use the confirmation.
        $second = $this->token($customer, [ApiScope::PRODUCTS_READ, ApiScope::ORDERS_CREATE]);
        self::assertTrue($this->call('write', $second, 'place_order', $arguments + ['confirmationToken' => $confirmation])['result']['isError']);

        $audit = $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE actor_id = ? AND action = 'order.placed' ORDER BY id DESC LIMIT 1", [$customer->id]);
        self::assertIsString($audit);
        self::assertSame('mcp', json_decode($audit, true)['via'] ?? null, 'The audit log names the MCP server.');
    }

    public function testExpiredConfirmationsAreRefused(): void
    {
        $customer = $this->createUser();
        $token = $this->token($customer, [ApiScope::TICKETS_WRITE, ApiScope::TICKETS_READ]);
        $tokenId = (int) $this->db->fetchValue('SELECT id FROM nx_api_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$customer->id]);
        $confirmations = $this->app->container()->get(Confirmations::class);
        $arguments = ['subject' => 'Hello', 'message' => 'Please help.'];
        $valid = $confirmations->issue($tokenId, 'open_ticket', $arguments);
        self::assertNull($confirmations->refusal($valid, $tokenId, 'open_ticket', $arguments));
        self::assertNotNull($confirmations->refusal($valid, $tokenId, 'reply_to_ticket', $arguments));
        self::assertNotNull($confirmations->refusal($valid, $tokenId + 1, 'open_ticket', $arguments));
        self::assertNotNull($confirmations->refusal($valid, $tokenId, 'open_ticket', ['message' => 'Please help.', 'subject' => 'Other']));
        self::assertNull($confirmations->refusal($valid, $tokenId, 'open_ticket', ['message' => 'Please help.', 'subject' => 'Hello']), 'Key order does not matter.');

        $this->clock()->freeze($this->clock()->now()->modify('+' . (Confirmations::TTL + 60) . ' seconds'));
        self::assertNotNull($confirmations->refusal($valid, $tokenId, 'open_ticket', $arguments));
        $expired = $this->call('write', $token, 'open_ticket', $arguments + ['confirmationToken' => $valid]);
        self::assertTrue($expired['result']['isError']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_tickets WHERE user_id = ?', [$customer->id]));
    }

    public function testRequestChecks(): void
    {
        $customer = $this->createUser();
        $token = $this->token($customer, [ApiScope::ACCOUNT_READ]);
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        self::assertSame(401, $this->mcp('read', null, $ping)->status());
        self::assertSame(401, $this->mcp('read', 'nbx_wrong', $ping)->status());

        $origin = (string) parse_url($this->app->container()->get(Config::class)->string('app.url'), PHP_URL_HOST);
        self::assertSame(403, $this->mcp('read', $token, $ping, ['HTTP_ORIGIN' => 'https://evil.example'])->status());
        self::assertSame(200, $this->mcp('read', $token, $ping, ['HTTP_ORIGIN' => 'https://' . $origin])->status());

        $get = $this->app->handle(Request::create('GET', '/mcp/read', [], [], ['REMOTE_ADDR' => $this->clientIp, 'HTTP_ACCEPT' => 'text/event-stream']));
        self::assertSame(405, $get->status());

        $this->settings->set('api.mcp_enabled', false);
        self::assertSame(404, $this->mcp('read', $token, $ping)->status());
        $this->settings->set('api.mcp_enabled', true);
        $this->settings->set('api.enabled', false);
        self::assertSame(404, $this->mcp('read', $token, $ping)->status(), 'The MCP server needs the REST API.');
    }
}
