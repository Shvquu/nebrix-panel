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

    public static function verify(string $publicKeyHex, ?string $signatureHex, ?string $timestamp, string $body, int $now): bool
    {
        if ($signatureHex === null || $timestamp === null
            || preg_match('/^[0-9a-fA-F]{64}$/', $publicKeyHex) !== 1
            || preg_match('/^[0-9a-fA-F]{128}$/', $signatureHex) !== 1
            || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return false;
        }
        $age = $now - (int) $timestamp;
        if ($age > self::MAX_AGE || $age < -60) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached((string) hex2bin($signatureHex), $timestamp . $body, (string) hex2bin($publicKeyHex));
        } catch (\SodiumException) {
            return false;
        }
    }
}
