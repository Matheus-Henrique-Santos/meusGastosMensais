<?php

namespace App\Http\Requests\Api;

use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Amounts arrive as positive integer cents; the type decides the sign, as in the app.
 */
class StoreTransactionRequest extends FormRequest
{
    public const MAX_CENTS = Ledger::MAX_ENTRY_CENTS;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'amount' => ['required', 'integer', 'min:1', 'max:'.self::MAX_CENTS],
            // Stops at the first error: a date in another format would also "fail" both limits.
            'occurred_on' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:2100-12-31'],
            'description' => ['required', 'string', 'max:140'],
            'account_id' => ['required', 'integer'],
            'to_account_id' => ['required_if:type,'.TransactionType::Transfer->value, 'nullable', 'integer'],
            'category_id' => ['nullable', 'integer', 'prohibited_if:type,'.TransactionType::Transfer->value],
            'paid' => ['sometimes', 'boolean'],
            'invoice_id' => ['nullable', 'integer', 'prohibited_unless:type,'.TransactionType::Transfer->value],
        ];
    }

    public function entry(): Entry
    {
        $type = TransactionType::from($this->string('type')->toString());

        return new Entry(
            type: $type,
            amount: Money::fromCents($this->integer('amount')),
            occurredOn: CarbonImmutable::createFromFormat('!Y-m-d', $this->string('occurred_on')->toString()) ?: CarbonImmutable::today(),
            description: trim($this->string('description')->toString()),
            accountId: $this->integer('account_id'),
            categoryId: $this->filled('category_id') ? $this->integer('category_id') : null,
            paid: $this->boolean('paid', true),
            toAccountId: $type === TransactionType::Transfer ? $this->integer('to_account_id') : null,
            invoiceId: $type === TransactionType::Transfer && $this->filled('invoice_id') ? $this->integer('invoice_id') : null,
        );
    }
}
