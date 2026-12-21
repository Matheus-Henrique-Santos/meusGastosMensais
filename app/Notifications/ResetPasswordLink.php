<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * The link to choose a new password. Encrypted in the queue: whoever reads the jobs
 * table must not be able to take over an account.
 */
class ResetPasswordLink extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(#[SensitiveParameter] public readonly string $token) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.users.expire');

        return (new MailMessage)
            ->subject('Crie uma nova senha no Meus Gastos')
            ->greeting("Olá, {$notifiable->name}!")
            ->line('Recebemos um pedido para trocar a senha da sua conta.')
            ->action('Criar nova senha', route('password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()]))
            ->line("O link vale por {$minutes} minutos e só pode ser usado uma vez.")
            ->line('Se não foi você que pediu, ignore este e-mail: a sua senha continua a mesma.');
    }
}
