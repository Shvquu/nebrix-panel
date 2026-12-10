<?php

declare(strict_types=1);

namespace Nebrix\Mcp;

use Nebrix\Core\Clock;
use Nebrix\Support\Signer;

/**
 * Confirmation tokens of write tools (DOCUMENTATION/MCP.md): the first
 * call of a write tool returns a token bound to the API token, the tool and
 * the exact arguments, valid for ten minutes and signed with a key derived
 * from APP_KEY (nothing is stored). Executing a confirmed call uses an
 * Idempotency-Key derived from the confirmation token, so repeating the
 * confirmed call (e.g. after a lost answer) returns the first result
 * instead of ordering or paying twice.
 */
final class Confirmations
{
    public const TTL = 600;

    private const PURPOSE = 'mcp-confirmation';

    public function __construct(
        private readonly Signer $signer,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, mixed> $arguments */
    public function issue(int $apiTokenId, string $tool, array $arguments): string
    {
        $payload = self::base64url((string) json_encode([
            'v' => 1,
            't' => $apiTokenId,
            'n' => $tool,
            'a' => self::hashArguments($arguments),
            'e' => $this->clock->now()->getTimestamp() + self::TTL,
            'r' => bin2hex(random_bytes(8)),
        ], JSON_THROW_ON_ERROR));

        return $payload . '.' . $this->signer->sign(self::PURPOSE, $payload, 48);
    }

    /**
     * Null when the token is valid for this call, else the reason.
     *
     * @param array<string, mixed> $arguments the arguments without the token
     */
    public function refusal(string $token, int $apiTokenId, string $tool, array $arguments): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || strlen($token) > 400 || !$this->signer->verify(self::PURPOSE, $parts[0], $parts[1], 48)) {
            return 'The confirmationToken is invalid. Call the tool without it to get a new one.';
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($data) || ($data['v'] ?? null) !== 1) {
            return 'The confirmationToken is invalid. Call the tool without it to get a new one.';
        }
        if (($data['t'] ?? null) !== $apiTokenId || ($data['n'] ?? null) !== $tool) {
            return 'The confirmationToken belongs to another tool or API token.';
        }
        if (!is_int($data['e'] ?? null) || $data['e'] < $this->clock->now()->getTimestamp()) {
            return 'The confirmationToken has expired. Call the tool without it to get a new one.';
        }
        if (!hash_equals((string) ($data['a'] ?? ''), self::hashArguments($arguments))) {
            return 'The arguments differ from the confirmed call. Call the tool without a confirmationToken to confirm the new arguments.';
        }

        return null;
    }

    /** Idempotency-Key of a confirmed call (same token → same key). */
    public static function idempotencyKey(string $token): string
    {
        return 'mcp-' . substr(hash('sha256', $token), 0, 48);
    }

    /** @param array<string, mixed> $arguments */
    private static function hashArguments(array $arguments): string
    {
        return hash('sha256', (string) json_encode(self::canonical($arguments), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    private static function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
