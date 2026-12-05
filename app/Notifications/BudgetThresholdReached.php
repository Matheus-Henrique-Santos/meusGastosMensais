<?php

namespace App\Notifications;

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
        return ['database', 'mail'];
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
