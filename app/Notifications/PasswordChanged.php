<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the owner of the account, who may not be the one who changed the password. Always
 * by e-mail, whatever the channel chosen for the budget alerts.
 */
class PasswordChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Sua senha do Meus Gastos foi alterada')
            ->greeting("Olá, {$notifiable->name}!")
            ->line('A senha da sua conta acabou de ser trocada. Os outros aparelhos em que você tinha entrado foram desconectados.')
            ->line('Não foi você? Crie outra senha agora.')
            ->action('Criar outra senha', route('password.request'))
            ->line('Os seus tokens de API continuam valendo. Se não foi você, revogue também os que estão em Tokens de API.');
    }
}
