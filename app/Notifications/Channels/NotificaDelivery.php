<?php

namespace App\Notifications\Channels;

use Closure;
use Illuminate\Notifications\SendQueuedNotifications;

/**
 * Queue middleware for notifications sent through notifica-api:
 * a definitive refusal fails the job now (no retries that would be refused again),
 * a 408/429 puts it back on the queue for the time Retry-After asks.
 * Anything else (connection errors, 5xx) is rethrown and follows the worker's
 * normal tries and backoff.
 */
final class NotificaDelivery
{
    /**
     * @param  Closure(SendQueuedNotifications): mixed  $next
     */
    public function handle(SendQueuedNotifications $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (NotificaRejected $exception) {
            $job->fail($exception);
        } catch (NotificaThrottled $exception) {
            $job->release($exception->retryAfterSeconds);
        }

        return null;
    }
}
