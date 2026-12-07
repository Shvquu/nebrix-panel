<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * Checks the Ed25519 signature Discord puts on every interaction request
 * (X-Signature-Ed25519 over timestamp + body, verified with the public key
 * of the application). Requests older than five minutes are refused as well.
 */
final class InteractionVerifier
{
    public const MAX_AGE = 300;

    public const MISSING_HEADERS = 'missing signature headers';
    public const INVALID_KEY = 'public key in the settings is not valid';
    public const MALFORMED = 'malformed signature or timestamp';
    public const CLOCK = 'timestamp outside the allowed window (check the server clock)';
    public const SIGNATURE = 'signature does not match the public key';

    public static function verify(string $publicKeyHex, ?string $signatureHex, ?string $timestamp, string $body, int $now): bool
    {
        return self::refusal($publicKeyHex, $signatureHex, $timestamp, $body, $now) === null;
    }

    /**
     * Why a request is refused (one of the constants), null when it is valid.
     */
    public static function refusal(string $publicKeyHex, ?string $signatureHex, ?string $timestamp, string $body, int $now): ?string
    {
        $publicKeyHex = trim($publicKeyHex);
        if (preg_match('/^[0-9a-fA-F]{64}$/', $publicKeyHex) !== 1) {
            return self::INVALID_KEY;
        }
        if ($signatureHex === null || $timestamp === null || $signatureHex === '' || $timestamp === '') {
            return self::MISSING_HEADERS;
        }
        if (preg_match('/^[0-9a-fA-F]{128}$/', $signatureHex) !== 1 || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return self::MALFORMED;
        }
        $age = $now - (int) $timestamp;
        if ($age > self::MAX_AGE || $age < -60) {
            return self::CLOCK;
        }

        try {
            $valid = sodium_crypto_sign_verify_detached((string) hex2bin($signatureHex), $timestamp . $body, (string) hex2bin($publicKeyHex));
        } catch (\SodiumException) {
            $valid = false;
        }

        return $valid ? null : self::SIGNATURE;
    }
}
