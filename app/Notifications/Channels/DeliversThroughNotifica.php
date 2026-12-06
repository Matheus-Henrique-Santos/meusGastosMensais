<?php

namespace App\Notifications\Channels;

/**
 * For queued notifications that may go through notifica-api: Laravel runs the
 * returned middleware around the queued send of each channel.
 */
trait DeliversThroughNotifica
{
    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return $channel === NotificaApiChannel::class ? [new NotificaDelivery] : [];
    }
}
