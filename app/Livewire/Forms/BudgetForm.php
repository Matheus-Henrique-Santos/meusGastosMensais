<?php

namespace App\Livewire\Forms;

use App\Enums\CategoryKind;
use App\Models\Budget;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class BudgetForm extends Form
{
    public ?Budget $budget = null;

    public string $categoryId = '';

    public string $amount = '';

    /** The month being saved (Y-m-d), set right before validation; never taken from the client. */
    private string $saving = '';

    public function blank(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function edit(Budget $budget): void
    {
        $this->resetErrorBag();
        $this->budget = $budget;
        $this->categoryId = (string) $budget->category_id;
        $this->amount = $budget->amount->toInput();
    }

    public function persist(User $owner, CarbonImmutable $month): Budget
    {
        $this->saving = $month->startOfMonth()->toDateString();
        $this->validate();

        $budget = $this->budget ?? new Budget;

        // The category and month are fixed once the budget exists; only the amount changes.
        if (! $budget->exists) {
            $budget->user()->associate($owner);
            $budget->forceFill([
                'category_id' => (int) $this->categoryId,
                'month' => $this->saving,
            ]);
        }

        $budget->fill(['amount' => Money::parse($this->amount)])->save();

        return $budget;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->budget->user_id ?? auth()->id();

        return [
            'categoryId' => $this->budget !== null ? [] : [
                'required',
                Rule::exists('categories', 'id')->where('user_id', $ownerId)->where('kind', CategoryKind::Expense->value),
                Rule::unique('budgets', 'category_id')->where('month', $this->saving),
            ],
            'amount' => ['required', new ValidMoney, function (string $attribute, mixed $value, Closure $fail): void {
                $money = Money::tryParse((string) $value);

                if ($money !== null && ($money->isZero() || $money->isNegative())) {
                    $fail('O valor planejado precisa ser maior que zero.');
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'categoryId.required' => 'Escolha a categoria.',
            'categoryId.exists' => 'Escolha uma das suas categorias de despesa.',
            'categoryId.unique' => 'Essa categoria já tem orçamento neste mês.',
            'amount.required' => 'Informe quanto pretende gastar.',
        ];
    }
}
