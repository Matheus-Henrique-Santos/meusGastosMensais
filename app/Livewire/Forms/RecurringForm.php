<?php

namespace App\Livewire\Forms;

use App\Enums\Frequency;
use App\Enums\TransactionType;
use App\Models\RecurringTransaction;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class RecurringForm extends Form
{
    public ?RecurringTransaction $recurring = null;

    public string $type = 'expense';

    public string $description = '';

    public string $amount = '';

    public string $accountId = '';

    public string $categoryId = '';

    public string $frequency = 'monthly';

    public string $startsOn = '';

    public string $endsOn = '';

    public function blank(): void
    {
        $this->resetErrorBag();
        $this->reset();
        $this->startsOn = CarbonImmutable::today()->toDateString();
    }

    public function edit(RecurringTransaction $recurring): void
    {
        $this->resetErrorBag();
        $this->recurring = $recurring;
        $this->type = $recurring->type->value;
        $this->description = $recurring->description;
        $this->amount = $recurring->amount->toInput();
        $this->accountId = (string) $recurring->account_id;
        $this->categoryId = (string) $recurring->category_id;
        $this->frequency = $recurring->frequency->value;
        $this->startsOn = $recurring->starts_on->toDateString();
        $this->endsOn = (string) $recurring->ends_on?->toDateString();
    }

    public function persist(User $owner): RecurringTransaction
    {
        $this->description = trim((string) preg_replace('/\s+/u', ' ', $this->description));

        $this->validate();

        $recurring = $this->recurring ?? new RecurringTransaction;
        $recurring->user()->associate($owner);
        $recurring->forceFill([
            'account_id' => (int) $this->accountId,
            'category_id' => $this->categoryId === '' ? null : (int) $this->categoryId,
        ]);
        $recurring->fill([
            'type' => TransactionType::from($this->type),
            'amount' => Money::parse($this->amount),
            'description' => $this->description,
            'frequency' => Frequency::from($this->frequency),
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn === '' ? null : $this->endsOn,
        ])->save();

        return $recurring;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->recurring->user_id ?? auth()->id();

        return [
            'type' => ['required', Rule::in([TransactionType::Income->value, TransactionType::Expense->value])],
            'description' => ['required', 'string', 'max:140'],
            'amount' => ['required', new ValidMoney, function (string $attribute, mixed $value, Closure $fail): void {
                $money = Money::tryParse((string) $value);

                if ($money !== null && ($money->isZero() || $money->isNegative())) {
                    $fail('O valor precisa ser maior que zero.');
                }
            }],
            'accountId' => ['required', Rule::exists('accounts', 'id')->where('user_id', $ownerId)->whereNull('archived_at')],
            // The category must be of the entry's kind: an expense never lands in "Salário".
            'categoryId' => ['nullable', Rule::exists('categories', 'id')->where('user_id', $ownerId)->where('kind', $this->type)],
            'frequency' => ['required', Rule::enum(Frequency::class)],
            'startsOn' => ['required', 'date_format:Y-m-d', ...$this->startRange()],
            'endsOn' => ['nullable', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->startsOn) === 1 && $value < $this->startsOn) {
                    $fail('O fim não pode ser antes do início.');
                }
            }],
        ];
    }

    /**
     * Up to a year back (older starts would only back-fill a pile of pending entries) and
     * five ahead. An existing recurrence keeps its start without tripping the window.
     *
     * @return list<string>
     */
    private function startRange(): array
    {
        if ($this->recurring !== null && $this->startsOn === $this->recurring->starts_on->toDateString()) {
            return [];
        }

        $today = CarbonImmutable::today();

        return ['after_or_equal:'.$today->subYear()->toDateString(), 'before_or_equal:'.$today->addYears(5)->toDateString()];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'description.required' => 'Descreva o lançamento (ex.: Aluguel).',
            'amount.required' => 'Informe o valor.',
            'accountId.required' => 'Escolha a conta.',
            'accountId.exists' => 'Escolha uma das suas contas ativas.',
            'categoryId.exists' => 'Escolha uma categoria do mesmo tipo do lançamento.',
            'startsOn.after_or_equal' => 'A primeira ocorrência pode ser de até um ano atrás.',
            'startsOn.before_or_equal' => 'A primeira ocorrência pode ser de até cinco anos à frente.',
            'startsOn.*' => 'Informe a data da primeira ocorrência.',
            'endsOn.date_format' => 'Data inválida.',
        ];
    }
}
