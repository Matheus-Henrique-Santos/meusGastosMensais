<?php

namespace App\Livewire\Forms;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Closure;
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
            'type' => ['required', Rule::enum(AccountType::class), $this->lockedOnceUsed(
                // Corrente ↔ poupança ↔ carteira is harmless; a card has invoices.
                fn (Account $account): bool => $this->type !== $account->type->value
                    && ($this->isCard() || $account->type === AccountType::CreditCard),
                'Esta conta já tem lançamentos, então não dá para transformá-la em cartão ou deixar de ser cartão. Crie uma conta nova e arquive esta.',
            )],
            'openingBalance' => ['required', ValidMoney::signed()],
            'closingDay' => [Rule::requiredIf($this->isCard()), 'nullable', 'integer', 'between:1,31', $this->lockedOnceUsed(
                fn (Account $account): bool => $account->closing_day !== null && (string) $account->closing_day !== $this->closingDay,
                'O cartão já tem compras em faturas, então o dia do fechamento não pode mudar.',
            )],
            'dueDay' => [Rule::requiredIf($this->isCard()), 'nullable', 'integer', 'between:1,31'],
            'creditLimit' => [Rule::requiredIf($this->isCard()), 'nullable', new ValidMoney],
        ];
    }

    /**
     * Fails when an account that already has entries would change in a way that breaks
     * them: a card turned into a checking account keeps invoices nobody can pay, and a
     * new closing day would leave past purchases on invoices of the old cycle.
     *
     * @param  Closure(Account): bool  $changes
     */
    private function lockedOnceUsed(Closure $changes, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($changes, $message): void {
            $account = $this->account;

            if ($account !== null && $changes($account) && $account->transactions()->exists()) {
                $fail($message);
            }
        };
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
            // Per rule, not "closingDay.*": a wildcard would also replace the lock messages.
            'closingDay.required' => 'Informe o dia do fechamento (1 a 31).',
            'closingDay.integer' => 'Informe o dia do fechamento (1 a 31).',
            'closingDay.between' => 'Informe o dia do fechamento (1 a 31).',
            'dueDay.*' => 'Informe o dia do vencimento (1 a 31).',
            'creditLimit.required' => 'Informe o limite do cartão.',
            'name.required' => 'Dê um nome para a conta.',
            'name.max' => 'Use no máximo 60 caracteres.',
            'name.unique' => 'Você já tem uma conta com este nome.',
            'type.required' => 'Escolha o tipo da conta.',
            'type.enum' => 'Escolha o tipo da conta.',
            'openingBalance.required' => 'Informe o saldo inicial (pode ser 0,00).',
        ];
    }
}
