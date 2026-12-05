<?php

namespace App\Livewire\Forms;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Illuminate\Validation\Rule;
use Livewire\Form;

class AccountForm extends Form
{
    public ?Account $account = null;

    public string $name = '';

    public string $type = 'checking';

    public string $openingBalance = '0,00';

    public string $closingDay = '';

    public string $dueDay = '';

    public string $creditLimit = '';

    public function edit(Account $account): void
    {
        $this->resetErrorBag();
        $this->account = $account;
        $this->name = $account->name;
        $this->type = $account->type->value;
        $this->openingBalance = $account->opening_balance->toInput();
        $this->closingDay = (string) $account->closing_day;
        $this->dueDay = (string) $account->due_day;
        $this->creditLimit = (string) $account->credit_limit?->toInput();
    }

    public function blank(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function persist(User $owner): Account
    {
        $this->name = trim($this->name);

        $this->validate();

        $account = $this->account ?? new Account;
        $account->user()->associate($owner);
        $isCard = $this->type === AccountType::CreditCard->value;

        $account->fill([
            'name' => $this->name,
            'type' => AccountType::from($this->type),
            'opening_balance' => Money::parse($this->openingBalance),
            'closing_day' => $isCard ? (int) $this->closingDay : null,
            'due_day' => $isCard ? (int) $this->dueDay : null,
            'credit_limit' => $isCard ? Money::parse($this->creditLimit) : null,
        ])->save();

        return $account;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->account->user_id ?? auth()->id();

        return [
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('accounts', 'name')->where('user_id', $ownerId)->ignore($this->account?->id),
            ],
            'type' => ['required', Rule::enum(AccountType::class)],
            'openingBalance' => ['required', ValidMoney::signed()],
            'closingDay' => [Rule::requiredIf($this->isCard()), 'nullable', 'integer', 'between:1,31'],
            'dueDay' => [Rule::requiredIf($this->isCard()), 'nullable', 'integer', 'between:1,31'],
            'creditLimit' => [Rule::requiredIf($this->isCard()), 'nullable', new ValidMoney],
        ];
    }

    private function isCard(): bool
    {
        return $this->type === AccountType::CreditCard->value;
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'closingDay.*' => 'Informe o dia do fechamento (1 a 31).',
            'dueDay.*' => 'Informe o dia do vencimento (1 a 31).',
            'creditLimit.required' => 'Informe o limite do cartão.',
            'name.required' => 'Dê um nome para a conta.',
            'name.max' => 'Use no máximo 60 caracteres.',
            'name.unique' => 'Você já tem uma conta com este nome.',
            'type.*' => 'Escolha o tipo da conta.',
            'openingBalance.required' => 'Informe o saldo inicial (pode ser 0,00).',
        ];
    }
}
