<?php

namespace App\Livewire\Transactions;

use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\InvalidEntry;
use App\Finance\InvoiceSummary;
use App\Finance\Ledger;
use App\Finance\MonthlySummary;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\TransactionForm;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The month's transactions with filters and totals, plus the create/edit modal.
 */
class TransactionList extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public TransactionForm $form;

    public bool $showModal = false;

    /** The card whose invoice the expense being edited paid. */
    public string $paidCardId = '';

    #[Url(as: 'mes')]
    public string $month = '';

    #[Url(as: 'conta')]
    public string $accountFilter = '';

    #[Url(as: 'categoria')]
    public string $categoryFilter = '';

    #[Url(as: 'tipo')]
    public string $typeFilter = '';

    #[Url(as: 'situacao')]
    public string $statusFilter = '';

    public function mount(): void
    {
        $this->month = $this->monthStart()->format('Y-m');
    }

    public function previousMonth(): void
    {
        $this->month = $this->monthStart()->subMonth()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->month = $this->monthStart()->addMonth()->format('Y-m');
    }

    public function clearFilters(): void
    {
        $this->reset('accountFilter', 'categoryFilter', 'typeFilter', 'statusFilter');
    }

    public function create(): void
    {
        $this->form->blank($this->accountFilter !== '' ? (int) $this->accountFilter : null);

        // New entries default to the month being viewed, so back-filling last month is one click.
        if (! $this->monthStart()->isSameMonth(CarbonImmutable::today())) {
            $this->form->occurredOn = $this->monthStart()->toDateString();
        }

        $this->showModal = true;
    }

    public function edit(int $id, Ledger $ledger): void
    {
        $this->form->edit($this->findAuthorized($id, 'update'), $ledger);
        $this->showModal = true;
    }

    public function save(Ledger $ledger): void
    {
        if ($this->form->transaction !== null) {
            Gate::authorize('update', $this->form->transaction);
        }

        // A card chosen in "Pagou a fatura de um cartão?" is what Salvar saves too.
        if ($this->form->transaction !== null && $this->paidCardId !== '' && Ledger::canPayCard($this->form->transaction)) {
            $this->markAsCardPayment($ledger);

            return;
        }

        $isNew = $this->form->transaction === null;
        $transaction = $this->form->persist($this->user(), $ledger);

        $this->closeModal();
        $this->say(($isNew ? 'Lançamento criado: ' : 'Lançamento atualizado: ').$transaction->description.'.');
    }

    /** Purchase (an old one) waiting for "was the credit already typed in?". */
    public ?int $legacyRefund = null;

    public function cancelLegacyRefund(): void
    {
        $this->legacyRefund = null;
    }

    public function togglePaid(int $id, Ledger $ledger): void
    {
        $transaction = $this->findAuthorized($id, 'update');

        try {
            $ledger->setPaid($transaction, ! $transaction->paid);
        } catch (InvalidEntry $e) {
            $this->complain($e->getMessage());
        }
    }

    /**
     * Refunds a card purchase in instalments: unbilled ones are cancelled, billed ones
     * come back as a credit on the open invoice.
     */
    public function refund(int $id, Ledger $ledger, string $billed = 'ask'): void
    {
        $transaction = $this->findAuthorized($id, 'delete');

        if ($billed === 'ask' && $ledger->refundNeedsConfirmation($transaction)) {
            $this->legacyRefund = $id;

            return;
        }

        $this->legacyRefund = null;
        $refund = $ledger->refundInstallments($transaction, $this->user(), creditBilled: $billed !== 'keep');

        if ($refund->changedNothing()) {
            $this->complain('Esta compra já foi estornada.');

            return;
        }

        $parts = [];

        if ($refund->cancelled > 0) {
            $parts[] = $refund->cancelled === 1 ? '1 parcela futura cancelada' : "{$refund->cancelled} parcelas futuras canceladas";
        }

        if ($refund->invoice !== null) {
            $parts[] = $refund->credited->format().' creditados na fatura de '.$refund->invoice->reference_month->format('m/Y');
        }

        $this->say('Compra estornada: '.implode('; ', $parts).'.');
    }

    public function delete(int $id, Ledger $ledger): void
    {
        $transaction = $this->findAuthorized($id, 'delete');

        if ($transaction->isInstallment()) {
            $this->refund($id, $ledger);

            return;
        }

        $ledger->delete($transaction);

        $this->say("Lançamento excluído: {$transaction->description}.");
    }

    /**
     * Switching between income and expense invalidates the chosen category.
     */
    public function updatedForm(mixed $value, string $key): void
    {
        if ($key === 'type') {
            $this->form->categoryId = '';
        }

        if ($key === 'toAccountId' || $key === 'type') {
            $this->form->invoiceId = '';
        }
    }

    /**
     * The expense being edited paid a card invoice: it becomes a transfer to that card. What
     * was changed in the form is saved first, in the same database transaction.
     */
    public function markAsCardPayment(Ledger $ledger): void
    {
        $expense = $this->findAuthorized($this->form->transaction->id ?? 0, 'update');

        if (! ctype_digit($this->paidCardId)) {
            $this->addError('paidCardId', 'Escolha o cartão.');

            return;
        }

        try {
            $expense = DB::transaction(function () use ($ledger, $expense): Transaction {
                $ledger->lockImports($this->user()->id);
                $expense = $this->form->isDirty() ? $this->form->persist($this->user(), $ledger) : $expense;

                $ledger->markAsCardPayment($this->user(), $expense, (int) $this->paidCardId);

                return $expense;
            });
        } catch (InvalidEntry $e) {
            // Rolled back: the form keeps what was typed, the model goes back to what is saved.
            $this->form->transaction?->refresh();
            $this->addError('paidCardId', $e->getMessage());

            return;
        }

        $this->closeModal();
        $this->say("{$expense->description} agora é pagamento de fatura e não conta mais como despesa.");
    }

    /**
     * The transfer being edited was not a card invoice: the money goes back to being an
     * expense. What was changed in the form is saved first, in the same transaction.
     */
    public function unmarkCardPayment(Ledger $ledger): void
    {
        $transfer = $this->findAuthorized($this->form->transaction->id ?? 0, 'update');

        try {
            $expense = DB::transaction(function () use ($ledger, $transfer): Transaction {
                $ledger->lockImports($this->user()->id);
                $transfer = $this->form->isDirty() ? $this->form->persist($this->user(), $ledger) : $transfer;

                return $ledger->unmarkCardPayment($transfer);
            });
        } catch (InvalidEntry $e) {
            $this->complain($e->getMessage());
            $this->closeModal();

            return;
        }

        $this->closeModal();
        $this->say("{$expense->description} voltou a ser uma despesa. Escolha a categoria dela em Editar.");
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->paidCardId = '';
        $this->resetErrorBag('paidCardId');
        $this->form->blank();
    }

    public function render(): View
    {
        $user = $this->user();
        $month = $this->monthStart();

        $transactions = $this->filtered($user, $month)
            ->with(['account:id,name', 'category:id,parent_id,name', 'category.parent:id,name'])
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->get();

        $accounts = $user->accounts()->orderByRaw('archived_at is not null')->orderBy('name')->get();
        $selected = $accounts->firstWhere('id', (int) $this->form->accountId);
        $categories = $user->categories()->whereNull('parent_id')->with(['children' => fn ($query) => $query->orderBy('name')])->orderBy('name')->get();
        $balanceByAccount = app(AccountBalances::class)->for($user);
        $editing = $this->showModal ? $this->form->transaction : null;

        return view('livewire.transactions.transaction-list', [
            'monthLabel' => $month->locale('pt_BR')->translatedFormat('F \d\e Y'),
            'days' => $transactions->groupBy(fn (Transaction $transaction) => $transaction->occurred_on->toDateString()),
            'summary' => $this->summary($user, $month),
            'accounts' => $accounts,
            'categories' => $categories,
            'total' => array_reduce($accounts->reject->isArchived()->all(), fn (Money $sum, $account) => $sum->add($balanceByAccount[$account->id]), Money::zero()),
            'types' => TransactionType::cases(),
            'paidInvoices' => $this->payableInvoices($accounts->firstWhere('id', (int) $this->form->toAccountId)),
            'payableCards' => $editing !== null && Ledger::canPayCard($editing)
                ? $accounts->filter(fn (Account $account): bool => ! $account->isArchived() && $account->billingCycle() !== null)
                : collect(),
            'cardPaid' => $editing !== null ? app(Ledger::class)->cardPaidBy($editing) : null,
            'canSplit' => $this->form->transaction === null && $this->form->type === TransactionType::Expense->value && $selected?->billingCycle() !== null,
        ]);
    }

    /**
     * @return Builder<Transaction>
     */
    private function filtered(User $user, CarbonImmutable $month): Builder
    {
        return Transaction::query()
            ->where('transactions.user_id', $user->id)
            ->whereBetween('occurred_on', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->when($this->accountFilter !== '', fn (Builder $query) => $query->where('account_id', (int) $this->accountFilter))
            ->when(TransactionType::tryFrom($this->typeFilter), fn (Builder $query, TransactionType $type) => $query->where('type', $type))
            ->when($this->statusFilter === 'pagos', fn (Builder $query) => $query->where('paid', true))
            ->when($this->statusFilter === 'pendentes', fn (Builder $query) => $query->where('paid', false))
            ->when($this->categoryFilter !== '', function (Builder $query): void {
                // A parent category also brings its subcategories.
                $id = (int) $this->categoryFilter;
                $query->whereIn('category_id', Category::query()
                    ->select('id')
                    ->where('user_id', $this->user()->id)
                    ->where(fn (Builder $inner) => $inner->whereKey($id)->orWhere('parent_id', $id)));
            });
    }

    private function summary(User $user, CarbonImmutable $month): MonthlySummary
    {
        /** @var object{income: int|string|null, expenses: int|string|null, pending: int|string|null} $row */
        $row = $this->filtered($user, $month)
            ->toBase()
            ->selectRaw("coalesce(sum(case when type = 'income' then amount end), 0) as income")
            ->selectRaw("coalesce(sum(case when type = 'expense' then amount end), 0) as expenses")
            ->selectRaw('count(case when paid = ? then 1 end) as pending', [false])
            ->first();

        // A credit on a card is not income: its invoice being paid counts in neither total,
        // a purchase given back lowers the expenses.
        $credits = $this->filtered($user, $month)
            ->where('type', TransactionType::Income)
            ->whereIn('account_id', $user->accounts()->select('id')->where('type', AccountType::CreditCard))
            ->get(['invoice_payment', 'amount']);
        $refunds = $credits->reject(fn (Transaction $credit): bool => $credit->invoice_payment);
        $cents = fn (Transaction $credit): int => $credit->amount->cents;

        return new MonthlySummary(
            Money::fromCents((int) $row->income - (int) $credits->sum($cents)),
            Money::fromCents((int) $row->expenses + (int) $refunds->sum($cents)),
            (int) $row->pending,
        );
    }

    /**
     * Invoices a transfer into a credit card can pay: the ones still owing plus the one it
     * already pays when editing. Empty when the destination is not a card.
     *
     * @return list<InvoiceSummary>
     */
    private function payableInvoices(?Account $to): array
    {
        if ($this->form->type !== TransactionType::Transfer->value || $to?->billingCycle() === null) {
            return [];
        }

        return array_values(array_filter(
            InvoiceSummary::forCard($to),
            fn (InvoiceSummary $summary): bool => ! $summary->remaining()->isZero() || (string) $summary->invoice->id === $this->form->invoiceId,
        ));
    }

    private function monthStart(): CarbonImmutable
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1
            ? CarbonImmutable::createFromFormat('!Y-m', $this->month)
            : null;

        return ($month ?: CarbonImmutable::today())->startOfMonth();
    }

    private function findAuthorized(int $id, string $ability): Transaction
    {
        $transaction = Transaction::query()->findOrFail($id);
        Gate::authorize($ability, $transaction);

        return $transaction;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
