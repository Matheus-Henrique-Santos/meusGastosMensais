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

    public function edit(Account $account): void
    {
        $this->resetErrorBag();
        $this->account = $account;
        $this->name = $account->name;
        $this->type = $account->type->value;
        $this->openingBalance = $account->opening_balance->toInput();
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
        $account->fill([
            'name' => $this->name,
            'type' => AccountType::from($this->type),
            'opening_balance' => Money::parse($this->openingBalance),
        ])->save();

        return $account;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->account?->user_id ?? auth()->id();

        return [
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('accounts', 'name')->where('user_id', $ownerId)->ignore($this->account?->id),
            ],
            'type' => ['required', Rule::enum(AccountType::class)],
            'openingBalance' => ['required', ValidMoney::signed()],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'name.required' => 'Dê um nome para a conta.',
            'name.max' => 'Use no máximo 60 caracteres.',
            'name.unique' => 'Você já tem uma conta com este nome.',
            'type.*' => 'Escolha o tipo da conta.',
            'openingBalance.required' => 'Informe o saldo inicial (pode ser 0,00).',
        ];
    }
}
