<?php

namespace App\Livewire\Forms;

use App\Models\CategorizationRule;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class RuleForm extends Form
{
    public ?CategorizationRule $rule = null;

    public string $contains = '';

    public string $categoryId = '';

    /** Empty string means "any account". */
    public string $accountId = '';

    public string $minAmount = '';

    public string $maxAmount = '';

    public string $priority = '0';

    public function blank(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function edit(CategorizationRule $rule): void
    {
        $this->resetErrorBag();
        $this->rule = $rule;
        $this->contains = $rule->contains;
        $this->categoryId = (string) $rule->category_id;
        $this->accountId = (string) $rule->account_id;
        $this->minAmount = (string) $rule->min_amount?->toInput();
        $this->maxAmount = (string) $rule->max_amount?->toInput();
        $this->priority = (string) $rule->priority;
    }

    /**
     * A starting point taken from an entry: its description, category and account.
     */
    public function fromTransaction(Transaction $transaction): void
    {
        $this->blank();
        $this->contains = mb_substr($transaction->description, 0, 80);
        $this->categoryId = (string) $transaction->category_id;
        $this->accountId = (string) $transaction->account_id;
    }

    public function persist(User $owner): CategorizationRule
    {
        $this->contains = trim((string) preg_replace('/\s+/u', ' ', $this->contains));

        $this->validate();

        $min = $this->minAmount === '' ? null : Money::parse($this->minAmount);
        $max = $this->maxAmount === '' ? null : Money::parse($this->maxAmount);

        $rule = $this->rule ?? new CategorizationRule;
        $rule->user()->associate($owner);
        $rule->category_id = (int) $this->categoryId;
        $rule->account_id = $this->accountId === '' ? null : (int) $this->accountId;
        $rule->fill([
            'contains' => $this->contains,
            'min_amount' => $min,
            'max_amount' => $max,
            'priority' => (int) $this->priority,
        ])->save();

        return $rule;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->rule->user_id ?? auth()->id();

        return [
            'contains' => ['required', 'string', 'min:2', 'max:80'],
            'categoryId' => ['required', Rule::exists('categories', 'id')->where('user_id', $ownerId)],
            'accountId' => ['nullable', Rule::exists('accounts', 'id')->where('user_id', $ownerId)],
            'minAmount' => ['nullable', new ValidMoney],
            'maxAmount' => ['nullable', new ValidMoney, function (string $attribute, mixed $value, Closure $fail): void {
                $min = Money::tryParse($this->minAmount);
                $max = Money::tryParse((string) $value);

                if ($min !== null && $max !== null && $max->cents < $min->cents) {
                    $fail('O valor máximo precisa ser maior ou igual ao mínimo.');
                }
            }],
            'priority' => ['required', 'integer', 'between:0,100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'contains.required' => 'Informe o texto que a descrição deve conter.',
            'contains.min' => 'Use pelo menos 2 caracteres.',
            'contains.max' => 'Use no máximo 80 caracteres.',
            'categoryId.required' => 'Escolha a categoria.',
            'categoryId.exists' => 'Escolha uma das suas categorias.',
            'accountId.exists' => 'Escolha uma das suas contas.',
            'priority.*' => 'A prioridade vai de 0 a 100.',
        ];
    }
}
