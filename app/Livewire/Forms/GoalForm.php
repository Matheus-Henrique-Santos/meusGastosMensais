<?php

namespace App\Livewire\Forms;

use App\Enums\AccountType;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class GoalForm extends Form
{
    public ?SavingsGoal $goal = null;

    public string $name = '';

    public string $target = '';

    public string $dueOn = '';

    public string $accountId = '';

    public function blank(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function edit(SavingsGoal $goal): void
    {
        $this->resetErrorBag();
        $this->goal = $goal;
        $this->name = $goal->name;
        $this->target = $goal->target->toInput();
        $this->dueOn = $goal->due_on?->toDateString() ?? '';
        $this->accountId = $goal->account_id === null ? '' : (string) $goal->account_id;
    }

    public function persist(User $owner): SavingsGoal
    {
        $this->name = trim(preg_replace('/\s+/u', ' ', $this->name) ?? '');
        $this->validate();

        $goal = $this->goal ?? new SavingsGoal;

        if (! $goal->exists) {
            $goal->user()->associate($owner);
        }

        $goal->fill([
            'name' => $this->name,
            'target' => Money::parse($this->target),
            'due_on' => $this->dueOn === '' ? null : $this->dueOn,
            'account_id' => $this->accountId === '' ? null : (int) $this->accountId,
        ])->save();

        return $goal;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->goal->user_id ?? auth()->id();

        return [
            'name' => ['required', 'string', 'max:80'],
            'target' => ['required', new ValidMoney, function (string $attribute, mixed $value, Closure $fail): void {
                $money = Money::tryParse((string) $value);

                if ($money !== null && $money->isZero()) {
                    $fail('A meta precisa ser maior que zero.');
                }
            }],
            'dueOn' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'accountId' => ['nullable', Rule::exists('accounts', 'id')
                ->where('user_id', $ownerId)
                ->whereNull('archived_at')
                ->where(fn ($query) => $query->where('type', '!=', AccountType::CreditCard->value))],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'name.required' => 'Dê um nome à meta.',
            'target.required' => 'Informe quanto quer juntar.',
            'dueOn.date_format' => 'Informe uma data válida.',
            'dueOn.after_or_equal' => 'O prazo não pode estar no passado.',
            'accountId.exists' => 'Escolha uma das suas contas ativas (cartões não guardam dinheiro).',
        ];
    }
}
