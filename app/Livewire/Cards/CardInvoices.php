<?php

namespace App\Livewire\Cards;

use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\Entry;
use App\Finance\InvalidEntry;
use App\Finance\InvoiceSummary;
use App\Finance\Ledger;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\Account;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * A credit card: limit, its invoices month by month with what is on each one, and
 * paying an invoice from another account.
 */
class CardInvoices extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    #[Locked]
    public int $accountId;

    #[Url(as: 'fatura')]
    public string $month = '';

    public bool $showPayment = false;

    public string $payFrom = '';

    public string $payAmount = '';

    public string $payOn = '';

    /** One per opened payment form: paying twice by double click records one payment. */
    public string $payKey = '';

    public function mount(int $accountId): void
    {
        $this->accountId = $accountId;
        $cycle = $this->account()->billingCycle();

        if ($cycle === null) {
            abort(404);
        }

        if ($this->month === '') {
            $this->month = $cycle->invoiceMonthFor(CarbonImmutable::today())->format('Y-m');
        }
    }

    public function select(string $month): void
    {
        $this->month = $month;
    }

    /** A pending purchase (a subscription, say) that the card did charge: from now on it adds up. */
    public function confirm(int $id, Ledger $ledger): void
    {
        $transaction = Transaction::query()
            ->where('account_id', $this->account()->id)
            ->whereNull('transfer_id')
            ->findOrFail($id);
        Gate::authorize('update', $transaction);

        $ledger->setPaid($transaction, true);

        $this->say("Cobrança confirmada: {$transaction->description}.");
        // The button is gone with the charge confirmed: the focus goes back to its line.
        $this->dispatch('focus-item', id: "invoice-item-{$transaction->id}");
    }

    public function openPayment(): void
    {
        $summary = $this->selected($this->summaries());
        abort_if($summary === null, 404);

        if ($this->coveredByAwaiting($summary)) {
            return;
        }

        $this->resetErrorBag();
        $this->payFrom = '';
        // A payment that came to the card and waits to be confirmed already pays part of it.
        $this->payAmount = $summary->remainingAfterAwaiting()->toInput();
        $this->payOn = CarbonImmutable::today()->toDateString();
        $this->payKey = (string) Str::uuid();
        $this->showPayment = true;
    }

    public function pay(Ledger $ledger): void
    {
        $summary = $this->selected($this->summaries());
        abort_if($summary === null, 404);

        if ($this->coveredByAwaiting($summary)) {
            $this->showPayment = false;

            return;
        }

        $this->validate([
            'payFrom' => ['required', 'integer'],
            'payAmount' => ['required', new ValidMoney],
            'payOn' => ['required', 'date_format:Y-m-d'],
        ], [
            'payFrom.*' => 'Escolha de qual conta sai o pagamento.',
            'payAmount.required' => 'Informe o valor.',
            'payOn.*' => 'Informe uma data válida.',
        ]);

        try {
            $ledger->payInvoice($this->user(), $summary->invoice, new Entry(
                type: TransactionType::Transfer,
                amount: Money::parse($this->payAmount),
                occurredOn: CarbonImmutable::createFromFormat('!Y-m-d', $this->payOn) ?: CarbonImmutable::today(),
                description: 'Pagamento da fatura '.$summary->invoice->reference_month->format('m/Y'),
                accountId: (int) $this->payFrom,
                submissionKey: $this->payKey !== '' ? $this->payKey : null,
            ));
        } catch (InvalidEntry $e) {
            $this->addError($e->field === 'amount' ? 'payAmount' : 'payFrom', $e->getMessage());

            return;
        }

        $this->showPayment = false;
        $this->say('Pagamento de '.Money::parse($this->payAmount)->format().' registrado.');
    }

    /**
     * Nothing to pay here until the person confirms the payment that came to the card: the
     * ledger, counting it already, would refuse the invoice as paid.
     */
    private function coveredByAwaiting(InvoiceSummary $summary): bool
    {
        if (! $summary->remainingAfterAwaiting()->isZero() || $summary->remaining()->isZero()) {
            return false;
        }

        $this->complain('O pagamento a confirmar já cobre esta fatura: confirme em Conexões bancárias.');

        return true;
    }

    public function closeModal(): void
    {
        $this->showPayment = false;
    }

    public function render(): View
    {
        $account = $this->account();
        $summaries = $this->summaries();
        $selected = $this->selected($summaries);
        $balance = app(AccountBalances::class)->for($this->user())[$account->id];
        $items = $selected === null ? collect() : Transaction::query()
            ->where('invoice_id', $selected->invoice->id)
            ->with(['category:id,name'])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();

        return view('livewire.cards.card-invoices', [
            'account' => $account,
            'summaries' => $summaries,
            'selected' => $selected,
            'items' => $items,
            // The payments on this invoice still waiting to be joined on the connections page.
            'awaitingIds' => $selected === null || $selected->awaiting->isZero() ? [] : array_map(intval(...), PendingCardJoin::query()
                ->open()
                ->whereIn('credit_id', $items->where('paid', true)->modelKeys())
                ->distinct()
                ->pluck('credit_id')
                ->all()),
            'limit' => $account->credit_limit ?? Money::zero(),
            'used' => $balance->negate(),
            'available' => ($account->credit_limit ?? Money::zero())->add($balance),
            'sources' => $this->user()->accounts()->whereNull('archived_at')->whereKeyNot($account->id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * @return list<InvoiceSummary>
     */
    private function summaries(): array
    {
        return InvoiceSummary::forCard($this->account(), awaitingApart: true);
    }

    /**
     * @param  list<InvoiceSummary>  $summaries
     */
    private function selected(array $summaries): ?InvoiceSummary
    {
        foreach ($summaries as $summary) {
            if ($summary->invoice->reference_month->format('Y-m') === $this->month) {
                return $summary;
            }
        }

        return null;
    }

    private function account(): Account
    {
        $account = Account::query()->findOrFail($this->accountId);
        Gate::authorize('view', $account);

        return $account;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
