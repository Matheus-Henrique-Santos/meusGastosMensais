<?php

namespace App\Notifications\Channels;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Laravel notification channel for the notifica-api service. The notification
 * builds the message with toNotifica($notifiable).
 *
 * Contract used (notifica-api v1, bearer API key "nt_…"):
 * - POST /v1/messages {channel, to, template, data, dedupe_key}
 *   with Idempotency-Key = dedupe_key → 202 {id} (200 when deduplicated or suppressed)
 *   | 4xx application/problem+json {type, title, status, code, detail} | 5xx.
 * Connection errors and 5xx are retried under the same key, so a retry never
 * sends twice; whatever still fails throws, and the queued notification retries.
 * 408/429 throw NotificaThrottled (back to the queue for Retry-After) and any other
 * 4xx NotificaRejected (fails for good); see NotificaDelivery. Exception messages
 * never carry the response body or the recipient.
 */
final class NotificaApiChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toNotifica')) {
            throw new RuntimeException($notification::class.' não sabe se enviar pelo notifica-api (falta toNotifica).');
        }

        $message = $notification->toNotifica($notifiable);

        if (! $message instanceof NotificaMessage) {
            return;
        }

        $key = config('alerts.notifica_api.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('notifica-api sem NOTIFICA_API_KEY.');
        }

        try {
            $response = Http::baseUrl((string) config('alerts.notifica_api.url'))
                ->withToken($key)
                ->withHeaders(['Idempotency-Key' => $message->dedupeKey])
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('alerts.notifica_api.timeout', 5))
                ->retry(
                    (int) config('alerts.notifica_api.retries', 2) + 1,
                    (int) config('alerts.notifica_api.retry_sleep_ms', 200),
                    fn (Throwable $exception): bool => $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError()),
                    throw: false,
                )
                ->post('/v1/messages', $message->toArray());
        } catch (ConnectionException $exception) {
            throw new RuntimeException('notifica-api fora do ar.', previous: $exception);
        }

        if ($response->successful()) {
            return;
        }

        $status = $response->status();

        if (in_array($status, [408, 429], true)) {
            throw NotificaThrottled::fromHeader($status, $response->header('Retry-After'));
        }

        if ($response->clientError()) {
            $code = $response->json('code');

            throw new NotificaRejected($status, is_string($code) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $code) === 1 ? $code : null);
        }

        throw new RuntimeException("notifica-api indisponível ({$status}).");
    }
}
