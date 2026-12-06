<?php

namespace App\Notifications;

use App\Enums\AlertChannel;
use App\Models\User;
use App\Notifications\Channels\NotificaApiChannel;

/**
 * Where an alert goes. With the "mail" driver (default) everything is e-mail, as it
 * always was. With "notifica-api" the service delivers: by WhatsApp to members who
 * prefer it and have a mobile number, by e-mail to everyone else.
 */
final class AlertRouting
{
    /** DDD + 9 + eight digits. */
    public const MOBILE = '/^[1-9]{2}9\d{8}$/';

    public static function usesNotifica(): bool
    {
        return config('alerts.driver') === 'notifica-api';
    }

    /** The Laravel channel that delivers to this notifiable: "mail" or the notifica-api channel. */
    public static function via(): string
    {
        return self::usesNotifica() ? NotificaApiChannel::class : 'mail';
    }

    /**
     * Channel and address notifica-api should use.
     *
     * @return array{0: 'email'|'whatsapp', 1: string}|null null when there is no address
     */
    public static function addressOf(object $notifiable): ?array
    {
        if ($notifiable instanceof User) {
            if ($notifiable->alert_channel === AlertChannel::WhatsApp && self::isMobile($notifiable->phone)) {
                return ['whatsapp', '+55'.$notifiable->phone];
            }

            return ['email', $notifiable->email];
        }

        $email = method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('mail') : null;

        return is_string($email) && $email !== '' ? ['email', $email] : null;
    }

    public static function isMobile(?string $phone): bool
    {
        return $phone !== null && preg_match(self::MOBILE, $phone) === 1;
    }
}
