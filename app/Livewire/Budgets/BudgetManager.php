<?php

namespace App\Livewire\Budgets;

use App\Actions\CopyBudgets;
use App\Enums\CategoryKind;
use App\Finance\BudgetLine;
use App\Finance\BudgetMonitor;
use App\Finance\BudgetReport;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\BudgetForm;
use App\Models\Budget;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Planned vs. spent per category for one month, with the latest budget alerts.
 */
class BudgetManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public BudgetForm $form;

    public bool $showModal = false;

    #[Url(as: 'mes')]
    public string $month = '';

    public function mount(): void
    {
        $this->month = $this->monthStart()->format('Y-m');
    }

    public function previousMonth(): void
    {
        $this->month = $this->monthStart()->subMonthNoOverflow()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->month = $this->monthStart()->addMonthNoOverflow()->format('Y-m');
    }

    public function create(): void
    {
        $this->form->blank();
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $this->form->edit($this->findAuthorized($id, 'update'));
        $this->showModal = true;
    }

    public function save(BudgetMonitor $monitor): void
    {
        if ($this->form->budget !== null) {
            Gate::authorize('update', $this->form->budget);
        }

        $isNew = $this->form->budget === null;
        $budget = $this->form->persist($this->user(), $this->monthStart());

        $monitor->rearm($this->user(), $budget);
        $monitor->check($this->user(), $this->monthStart());

        $this->closeModal();
        $this->say($isNew ? 'Orçamento criado.' : 'Orçamento atualizado.');
    }

    public function delete(int $id): void
    {
        $this->findAuthorized($id, 'delete')->delete();

        $this->say('Orçamento excluído.');
    }

    public function copyPrevious(CopyBudgets $copy): void
    {
        $count = $copy->handle($this->user(), $this->monthStart());

        $this->say(match ($count) {
            0 => 'Nada a copiar: o mês anterior não tem orçamentos que faltem aqui.',
            1 => '1 orçamento copiado do mês anterior.',
            default => "{$count} orçamentos copiados do mês anterior.",
        });
    }

    public function dismissAlerts(): void
    {
        $this->user()->unreadNotifications()
            ->where('type', BudgetThresholdReached::class)
            ->update(['read_at' => now()]);
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->form->blank();
    }

    public function render(): View
    {
        $user = $this->user();
        $month = $this->monthStart();
        $lines = BudgetReport::for($user, $month);
        $budgeted = $lines->map(fn (BudgetLine $line): int => $line->budget->category_id)->all();

        // A subcategory is already inside its parent's line: with both budgeted, only the parent adds up.
        $topLines = $lines->reject(fn (BudgetLine $line): bool => in_array($line->budget->category->parent_id, $budgeted, true));

        return view('livewire.budgets.budget-manager', [
            'lines' => $lines,
            'monthLabel' => $month->locale('pt_BR')->translatedFormat('F \d\e Y'),
            'planned' => Money::fromCents((int) $topLines->sum(fn (BudgetLine $line): int => $line->planned()->cents)),
            'spent' => Money::fromCents((int) $topLines->sum(fn (BudgetLine $line): int => $line->spent->cents)),
            'categories' => $user->categories()
                ->where('kind', CategoryKind::Expense->value)
                ->whereNull('parent_id')
                ->with(['children' => fn ($query) => $query->orderBy('name')])
                ->orderBy('name')
                ->get(),
            'budgeted' => $budgeted,
            'editing' => $this->form->budget?->loadMissing('category.parent')->category->fullName(),
            'canCopy' => $user->budgets()->whereDate('month', $month->subMonthNoOverflow()->toDateString())->whereNotIn('category_id', $budgeted)->exists(),
            'alerts' => $user->unreadNotifications()->where('type', BudgetThresholdReached::class)->latest()->limit(5)->get(),
        ]);
    }

    private function monthStart(): CarbonImmutable
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1
            ? CarbonImmutable::createFromFormat('!Y-m', $this->month)
            : null;

        return ($month ?: CarbonImmutable::today())->startOfMonth();
    }

    private function findAuthorized(int $id, string $ability): Budget
    {
        $budget = Budget::query()->findOrFail($id);
        Gate::authorize($ability, $budget);

        return $budget;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
