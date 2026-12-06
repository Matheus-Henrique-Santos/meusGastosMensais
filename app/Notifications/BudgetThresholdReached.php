<?php

namespace App\Notifications;

use App\Notifications\Channels\DeliversThroughNotifica;
use App\Notifications\Channels\NotificaMessage;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Alimentação reached 80% of the budget for December". Carries plain values so the
 * queued copy says what was true when it fired, even if the budget changes later.
 */
class BudgetThresholdReached extends Notification implements ShouldQueue
{
    use DeliversThroughNotifica;
    use Queueable;

    public function __construct(
        public readonly string $category,
        public readonly string $month,
        public readonly int $threshold,
        public readonly int $spentCents,
        public readonly int $plannedCents,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', AlertRouting::via()];
    }

    public function headline(): string
    {
        return $this->threshold >= 100
            ? "Orçamento de {$this->category} estourado em ".$this->monthLabel()
            : "{$this->category} chegou a {$this->threshold}% do orçamento de ".$this->monthLabel();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $spent = Money::fromCents($this->spentCents)->format();
        $planned = Money::fromCents($this->plannedCents)->format();

        return (new MailMessage)
            ->subject($this->headline())
            ->greeting('Olá!')
            ->line("Você já gastou {$spent} de {$planned} planejados para {$this->category}.")
            ->action('Ver orçamentos', route('budgets.index', ['mes' => $this->month]))
            ->line('Você recebe este aviso uma vez ao chegar a 80% e outra ao passar de 100%.');
    }

    /** For the notifica-api driver: WhatsApp or e-mail, as the member prefers. */
    public function toNotifica(object $notifiable): ?NotificaMessage
    {
        $address = AlertRouting::addressOf($notifiable);

        if ($address === null) {
            return null;
        }

        return new NotificaMessage(
            channel: $address[0],
            to: $address[1],
            template: (string) config('alerts.notifica_api.templates.budget_alert'),
            data: [
                'headline' => $this->headline(),
                'category' => $this->category,
                'month' => $this->monthLabel(),
                'threshold' => $this->threshold,
                'spent' => Money::fromCents($this->spentCents)->format(),
                'planned' => Money::fromCents($this->plannedCents)->format(),
                'url' => route('budgets.index', ['mes' => $this->month]),
            ],
            dedupeKey: $this->dedupeKey(),
        );
    }

    /**
     * The id Laravel gives this notification before queueing it, so retries of the
     * job reuse the key. Not category+month+threshold alone: after the planned amount
     * is raised the threshold re-arms and a new alert must go out (BudgetMonitor::rearm).
     */
    public function dedupeKey(): string
    {
        return 'budget-alert:'.($this->id ?? hash('sha256', implode('|', [$this->category, $this->month, $this->threshold, $this->spentCents, $this->plannedCents])));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'headline' => $this->headline(),
            'category' => $this->category,
            'month' => $this->month,
            'threshold' => $this->threshold,
            'spent' => $this->spentCents,
            'planned' => $this->plannedCents,
        ];
    }

    private function monthLabel(): string
    {
        return CarbonImmutable::parse($this->month.'-01')->locale('pt_BR')->translatedFormat('F \\d\\e Y');
    }
}
