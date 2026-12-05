<?php

namespace App\Notifications;

use App\Enums\HouseholdRole;
use App\Models\HouseholdInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The e-mail with the link to join a household. The token travels only in this message.
 */
class HouseholdInvitationSent extends Notification implements ShouldQueue
{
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
        return ['mail'];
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
}
