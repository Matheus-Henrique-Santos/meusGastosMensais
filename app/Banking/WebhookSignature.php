<?php

namespace App\Banking;

/**
 * HMAC-SHA256 over "{timestamp}.{raw body}", sent as hex in X-Signature with the Unix
 * timestamp in X-Timestamp. Signing the timestamp and refusing old ones stops a
 * captured request from being replayed later; hash_equals keeps the comparison
 * constant-time.
 */
final class WebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(string $secret, string $timestamp, string $body, string $signature, int $now): bool
    {
        if (! ctype_digit($timestamp) || abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $timestamp, $body), strtolower($signature));
    }
}
