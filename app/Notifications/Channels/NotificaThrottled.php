<?php

namespace App\Notifications\Channels;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * notifica-api asked to come back later (429 Too Many Requests or 408 Request
 * Timeout). The queued notification goes back to the queue for the time the
 * service asked for (NotificaDelivery), under the same Idempotency-Key.
 */
final class NotificaThrottled extends RuntimeException
{
    /** Never wait longer than this, whatever the header says. */
    public const MAX_WAIT_SECONDS = 3600;

    /** Without Retry-After. */
    public const DEFAULT_WAIT_SECONDS = 30;

    public function __construct(public readonly int $status, public readonly int $retryAfterSeconds)
    {
        parent::__construct("notifica-api pediu para tentar de novo em {$retryAfterSeconds} s ({$status}).");
    }

    public static function fromHeader(int $status, ?string $retryAfter): self
    {
        return new self($status, self::secondsFrom($retryAfter));
    }

    /** Retry-After as delta-seconds or HTTP-date, limited to 1 s..1 h; missing or unreadable → default. */
    public static function secondsFrom(?string $retryAfter): int
    {
        $value = trim((string) $retryAfter);

        if ($value === '') {
            return self::DEFAULT_WAIT_SECONDS;
        }

        if (ctype_digit($value)) {
            $seconds = (int) $value;
        } else {
            $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new DateTimeZone('UTC')); // the format has a literal GMT

            if ($date === false) {
                return self::DEFAULT_WAIT_SECONDS;
            }

            $seconds = $date->getTimestamp() - CarbonImmutable::now()->getTimestamp();
        }

        return max(1, min(self::MAX_WAIT_SECONDS, $seconds));
    }
}
