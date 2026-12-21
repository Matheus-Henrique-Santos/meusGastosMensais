<?php

namespace App\Livewire\Forms;

use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\Ledger;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

/**
 * Input checks only (formats, required fields). Ownership, category kind and the
 * transfer pair are the Ledger's rules; its errors come back next to the right field.
 */
class TransactionForm extends Form
{
    public ?Transaction $transaction = null;

    public string $type = 'expense';

    public string $description = '';

    public string $amount = '';

    public string $occurredOn = '';

    public string $accountId = '';

    public string $toAccountId = '';

    public string $categoryId = '';

    /** Transfers into a credit card: the invoice paid; empty picks one. */
    public string $invoiceId = '';

    public bool $paid = true;

    /** Credit card purchases only. */
    public string $installments = '1';

    /** Renewed each time the form opens blank: a double submit records one entry. */
    public string $submissionKey = '';

    /**
     * The fields as they were when the edit began, so that "É pagamento de fatura" and
     * "voltar a ser despesa" know whether there are changes to keep first.
     *
     * @var array<string, string|bool>
     */
    public array $original = [];

    public function blank(?int $accountId = null): void
    {
        $this->resetErrorBag();
        $this->reset();
        $this->occurredOn = CarbonImmutable::today()->toDateString();
        $this->accountId = (string) $accountId;
        $this->submissionKey = (string) Str::uuid();
    }

    public function edit(Transaction $transaction, Ledger $ledger): void
    {
        $this->resetErrorBag();

        if ($transaction->isTransfer()) {
            [$out, $in] = $ledger->legs($transaction);
            $transaction = $out;
            $this->toAccountId = (string) $in->account_id;
            $this->invoiceId = (string) $in->invoice_id;
        } else {
            $this->toAccountId = '';
            $this->invoiceId = '';
        }

        $this->transaction = $transaction;
        $this->type = $transaction->type->value;
        $this->description = $transaction->description;
        $this->amount = Money::fromCents(abs($transaction->amount->cents))->toInput();
        $this->occurredOn = $transaction->occurred_on->toDateString();
        $this->accountId = (string) $transaction->account_id;
        $this->categoryId = (string) $transaction->category_id;
        $this->paid = $transaction->paid;
        $this->original = $this->fields();
    }

    /** Something was changed in the edit and not saved yet. */
    public function isDirty(): bool
    {
        return $this->transaction !== null && $this->fields() !== $this->original;
    }

    /**
     * @return array<string, string|bool>
     */
    private function fields(): array
    {
        return [
            'type' => $this->type,
            'description' => trim($this->description),
            'amount' => $this->amount,
            'occurredOn' => $this->occurredOn,
            'accountId' => $this->accountId,
            'toAccountId' => $this->toAccountId,
            'categoryId' => $this->categoryId,
            'invoiceId' => $this->invoiceId,
            'paid' => $this->paid,
        ];
    }

    public function persist(User $user, Ledger $ledger): Transaction
    {
        $this->description = trim($this->description);

        $this->validate();

        $type = TransactionType::from($this->type);
        $installments = (int) $this->installments;

        try {
            if ($this->transaction === null && $type === TransactionType::Expense && $installments > 1) {
                return $ledger->purchase($user, new Entry(
                    type: $type,
                    amount: Money::parse($this->amount),
                    occurredOn: CarbonImmutable::createFromFormat('!Y-m-d', $this->occurredOn) ?: CarbonImmutable::today(),
                    description: $this->description,
                    accountId: (int) $this->accountId,
                    categoryId: $this->categoryId !== '' ? (int) $this->categoryId : null,
                    submissionKey: $this->submissionKey !== '' ? $this->submissionKey : null,
                ), $installments)[0];
            }

            return $ledger->save($user, new Entry(
                type: $type,
                amount: Money::parse($this->amount),
                occurredOn: CarbonImmutable::createFromFormat('!Y-m-d', $this->occurredOn) ?: CarbonImmutable::today(),
                description: $this->description,
                accountId: (int) $this->accountId,
                categoryId: $type !== TransactionType::Transfer && $this->categoryId !== '' ? (int) $this->categoryId : null,
                paid: $this->paid,
                toAccountId: $type === TransactionType::Transfer && $this->toAccountId !== '' ? (int) $this->toAccountId : null,
                invoiceId: $type === TransactionType::Transfer && $this->invoiceId !== '' ? (int) $this->invoiceId : null,
                submissionKey: $this->transaction === null && $this->submissionKey !== '' ? $this->submissionKey : null,
            ), $this->transaction);
        } catch (InvalidEntry $e) {
            throw ValidationException::withMessages(["form.{$e->field}" => $e->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'description' => ['required', 'string', 'max:140'],
            'amount' => ['required', new ValidMoney],
            'occurredOn' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:2100-12-31'],
            'accountId' => ['required', 'integer'],
            'toAccountId' => [Rule::requiredIf($this->type === TransactionType::Transfer->value), 'nullable', 'integer'],
            'categoryId' => ['nullable', 'integer'],
            'invoiceId' => ['nullable', 'integer'],
            'paid' => ['boolean'],
            'installments' => ['required', 'integer', 'between:1,'.Ledger::MAX_INSTALLMENTS],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'type.*' => 'Escolha o tipo do lançamento.',
            'description.required' => 'Descreva o lançamento.',
            'description.max' => 'Use no máximo 140 caracteres.',
            'amount.required' => 'Informe o valor.',
            'occurredOn.*' => 'Informe uma data válida.',
            'accountId.*' => 'Escolha a conta.',
            'toAccountId.*' => 'Escolha a conta de destino.',
            'categoryId.*' => 'Escolha uma categoria válida.',
            'invoiceId.*' => 'Escolha uma fatura válida.',
            'installments.*' => 'Escolha de 1 a '.Ledger::MAX_INSTALLMENTS.' parcelas.',
        ];
    }
}
