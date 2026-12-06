<?php

namespace App\Notifications;

use App\Enums\HouseholdRole;
use App\Models\HouseholdInvitation;
use App\Notifications\Channels\DeliversThroughNotifica;
use App\Notifications\Channels\NotificaMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The e-mail with the link to join a household (by notifica-api when it is the alerts
 * driver). The token travels only in this message.
 */
class HouseholdInvitationSent extends Notification implements ShouldQueue
{
    use DeliversThroughNotifica;
    use Queueable;

    public function __construct(
        public readonly string $household,
        public readonly string $inviter,
        public readonly HouseholdRole $role,
        public readonly string $token,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [AlertRouting::via()];
    }

    public function url(): string
    {
        return route('invitations.show', ['token' => $this->token]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->inviter} convidou você para a família {$this->household}")
            ->greeting('Olá!')
            ->line("{$this->inviter} quer compartilhar contas com você no Meus Gastos, na família {$this->household}.")
            ->line('Seu papel: '.mb_strtolower($this->role->label()).'. '.$this->role->description())
            ->action('Ver convite', $this->url())
            ->line('O convite vale por '.HouseholdInvitation::DAYS_VALID.' dias e só funciona uma vez. Se não conhece quem enviou, ignore este e-mail.');
    }

    public function toNotifica(object $notifiable): ?NotificaMessage
    {
        $address = AlertRouting::addressOf($notifiable);

        if ($address === null) {
            return null;
        }

        return new NotificaMessage(
            channel: $address[0],
            to: $address[1],
            template: (string) config('alerts.notifica_api.templates.household_invitation'),
            data: [
                'household' => $this->household,
                'inviter' => $this->inviter,
                'role' => $this->role->label(),
                'url' => $this->url(),
                'days_valid' => HouseholdInvitation::DAYS_VALID,
            ],
            // One invitation token, one message, however many times the job retries.
            dedupeKey: 'household-invitation:'.hash('sha256', $this->token),
        );
    }
}
