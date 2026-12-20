<?php

namespace App\Livewire\Goals;

use App\Enums\AccountType;
use App\Finance\GoalProgress;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\GoalForm;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Savings goals with their progress and how much to put aside each month to make it
 * by the deadline. Goals tied to an account move with that account's balance; the
 * others take contributions (or withdrawals) recorded here.
 */
class GoalManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public GoalForm $form;

    public bool $showModal = false;

    public ?int $contributingTo = null;

    public string $contribution = '';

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

    public function save(): void
    {
        if ($this->form->goal !== null) {
            Gate::authorize('update', $this->form->goal);
        }

        $isNew = $this->form->goal === null;
        $goal = $this->form->persist($this->user());

        $this->closeModal();
        $this->say(($isNew ? 'Meta criada' : 'Meta atualizada').": {$goal->name}.");
    }

    public function delete(int $id): void
    {
        $goal = $this->findAuthorized($id, 'delete');
        $goal->delete();

        $this->say("Meta excluída: {$goal->name}. O dinheiro nas suas contas não muda.");
    }

    public function startContribution(int $id): void
    {
        $goal = $this->findAuthorized($id, 'update');
        abort_if($goal->account_id !== null, 422);

        $this->resetErrorBag();
        [$this->contributingTo, $this->contribution] = [$goal->id, ''];
    }

    public function contribute(): void
    {
        $goal = $this->findAuthorized((int) $this->contributingTo, 'update');
        abort_if($goal->account_id !== null, 422);

        $this->validate(['contribution' => ['required', ValidMoney::signed(), function (string $attribute, mixed $value, Closure $fail): void {
            if (Money::tryParse((string) $value)?->isZero()) {
                $fail('Informe um valor diferente de zero.');
            }
        }]], ['contribution.required' => 'Informe o valor guardado (ou negativo para uma retirada).']);

        $amount = Money::parse($this->contribution);
        $goal->contributions()->create(['amount' => $amount, 'contributed_on' => CarbonImmutable::today()]);

        $this->contributingTo = null;
        $this->say(($amount->isNegative() ? 'Retirada de '.$amount->negate()->format() : 'Aporte de '.$amount->format())." registrado em {$goal->name}.");
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->contributingTo = null;
        $this->form->blank();
    }

    public function render(): View
    {
        $user = $this->user();

        return view('livewire.goals.goal-manager', [
            'goals' => app(GoalProgress::class)->for($user),
            'accounts' => $user->accounts()->whereNull('archived_at')->where('type', '!=', AccountType::CreditCard->value)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function findAuthorized(int $id, string $ability): SavingsGoal
    {
        $goal = SavingsGoal::query()->findOrFail($id);
        Gate::authorize($ability, $goal);

        return $goal;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
