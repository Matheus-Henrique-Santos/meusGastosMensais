<?php

namespace App\Livewire\Households;

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\Ledger;
use App\Households\HouseholdAccess;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * An account seen through the household: its balance and the month's entries with who
 * typed each one in. Members record income and expenses with the owner's categories;
 * read-only people only look. Access is checked again on every action.
 */
class SharedAccount extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    #[Locked]
    public int $accountId;

    #[Url(as: 'mes')]
    public string $month = '';

    public string $type = 'expense';

    public string $amount = '';

    public string $occurredOn = '';

    public string $description = '';

    public string $categoryId = '';

    public bool $paid = true;

    public function mount(int $accountId): void
    {
        $this->accountId = $accountId;
        $this->account();

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month)) {
            $this->month = CarbonImmutable::today()->format('Y-m');
        }

        $this->occurredOn = CarbonImmutable::today()->toDateString();
    }

    public function previousMonth(): void
    {
        $this->month = $this->monthStart()->subMonth()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->month = $this->monthStart()->addMonth()->format('Y-m');
    }

    public function record(Ledger $ledger): void
    {
        $account = $this->account();
        Gate::authorize('record', $account);

        $this->validate([
            'type' => ['required', Rule::in([TransactionType::Income->value, TransactionType::Expense->value])],
            'amount' => ['required', new ValidMoney],
            'occurredOn' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:2100-12-31'],
            'description' => ['required', 'string', 'max:140'],
            'categoryId' => ['nullable', 'integer'],
            'paid' => ['boolean'],
        ], [
            'type.*' => 'Escolha receita ou despesa.',
            'amount.required' => 'Informe o valor.',
            'occurredOn.*' => 'Informe uma data válida.',
            'description.required' => 'Descreva o lançamento.',
            'description.max' => 'Use no máximo 140 caracteres.',
        ]);

        $entry = new Entry(
            type: TransactionType::from($this->type),
            amount: Money::parse($this->amount),
            occurredOn: CarbonImmutable::parse($this->occurredOn),
            description: trim($this->description),
            accountId: $account->id,
            categoryId: $this->categoryId !== '' ? (int) $this->categoryId : null,
            paid: $this->paid,
        );

        try {
            // The owner's books: their account, their categories, their budgets.
            $ledger->save($account->user()->firstOrFail(), $entry, actor: $this->user());
        } catch (InvalidEntry $e) {
            $this->addError(match ($e->field) {
                'amount' => 'amount',
                'categoryId' => 'categoryId',
                default => 'description',
            }, $e->getMessage());

            return;
        }

        $this->reset('amount', 'description', 'categoryId');
        $this->month = $entry->occurredOn->format('Y-m');
        $this->say("Lançado em {$account->name}: {$entry->description}.");
    }

    public function delete(int $id, Ledger $ledger): void
    {
        $account = $this->account();
        $transaction = Transaction::query()->where('account_id', $account->id)->findOrFail($id);
        Gate::authorize('deleteShared', $transaction);

        try {
            $ledger->delete($transaction);
        } catch (InvalidEntry $e) {
            $this->complain($e->getMessage());

            return;
        }

        $this->say("Lançamento excluído: {$transaction->description}.");
    }

    public function render(AccountBalances $balances, HouseholdAccess $access): View
    {
        $account = $this->account();
        $user = $this->user();
        $start = $this->monthStart();

        $transactions = Transaction::query()
            ->where('account_id', $account->id)
            ->whereBetween('occurred_on', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->with(['category:id,name', 'creator:id,name'])
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->get();

        $canRecord = Gate::allows('record', $account);
        // The role is read once; asking the policy per row would query it for every entry.
        $role = $canRecord ? $access->roleOver($user, $account) : null;
        $kind = $this->type === TransactionType::Income->value ? CategoryKind::Income : CategoryKind::Expense;

        return view('livewire.households.shared-account', [
            'account' => $account,
            'owner' => $account->user()->value('name'),
            'isOwner' => $account->user_id === $user->id,
            'canRecord' => $canRecord,
            'balance' => $balances->ofAccounts([$account->id])[$account->id] ?? $account->opening_balance,
            'transactions' => $transactions,
            'deletable' => $canRecord ? $transactions->filter(fn (Transaction $t): bool => $access->deleteDecision($user, $t, $role)->allowed())->modelKeys() : [],
            'categories' => Category::query()
                ->where('user_id', $account->user_id)
                ->where('kind', $kind)
                ->whereNull('parent_id')
                ->with(['children' => fn ($query) => $query->orderBy('name')])
                ->orderBy('name')
                ->get(),
            'monthLabel' => $start->locale('pt_BR')->translatedFormat('F \\d\\e Y'),
        ]);
    }

    private function account(): Account
    {
        $account = Account::query()->findOrFail($this->accountId);
        Gate::authorize('viewShared', $account);

        return $account;
    }

    private function monthStart(): CarbonImmutable
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1
            ? CarbonImmutable::createFromFormat('!Y-m', $this->month)
            : null;

        return ($month ?: CarbonImmutable::today())->startOfMonth();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
