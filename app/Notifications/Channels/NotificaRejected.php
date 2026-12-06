<?php

namespace App\Notifications\Channels;

use RuntimeException;

/**
 * notifica-api refused the message for good (4xx other than 408/429): a bad template,
 * an invalid recipient, a revoked key. Sending it again would be refused again, so
 * the queued notification fails at once instead of retrying (NotificaDelivery).
 *
 * The message names the status and the service's error code only, never the
 * response body or the recipient, so failed_jobs and logs carry no phone or e-mail.
 */
final class NotificaRejected extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly ?string $errorCode)
    {
        parent::__construct('notifica-api recusou a mensagem ('.$status.($errorCode !== null ? ' '.$errorCode : '').').');
    }
}
