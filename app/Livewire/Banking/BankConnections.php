<?php

namespace App\Livewire\Banking;

use App\Banking\BankingManager;
use App\Banking\BankSync;
use App\Banking\ProviderUnavailable;
use App\Enums\ConnectionStatus;
use App\Finance\InvalidEntry;
use App\Finance\Ledger;
use App\Jobs\SyncBankConnection;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\PendingCardJoin;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Connections to account aggregators: connect, choose which of the person's accounts
 * each external account feeds, sync on demand and disconnect. Movements already
 * brought in stay when a connection or link is removed.
 */
class BankConnections extends Component
{
    use ShowsFeedback;

    /**
     * Entries of a bank account that went to another account before, waiting for the person
     * to say whether they should follow it.
     *
     * @var array{link: int, from: string, to: string, count: int}|null
     */
    #[Locked]
    public ?array $moveOffer = null;

    public function connect(string $provider): void
    {
        $banking = app(BankingManager::class);
        abort_unless($banking->has($provider), 404);

        $user = $this->user();
        $driver = $banking->driver($provider);

        $connection = new BankConnection([
            'provider' => $provider,
            'external_id' => $driver->connect((string) $user->id),
            'status' => ConnectionStatus::Active,
        ]);
        $connection->user()->associate($user);

        try {
            $accounts = $driver->accounts($connection);
        } catch (ProviderUnavailable $e) {
            $this->complain('Não foi possível conectar: '.$e->getMessage());

            return;
        }

        DB::transaction(function () use ($connection, $accounts): void {
            $connection->save();

            foreach ($accounts as $external) {
                $connection->links()->create([
                    'external_account_id' => $external->id,
                    'name' => mb_substr($external->name, 0, 120),
                    'mask' => mb_substr($external->mask, 0, 20),
                ]);
            }
        });

        $this->say("{$banking->label($provider)} conectado. Escolha qual conta sua recebe cada conta do banco e sincronize.");
    }

    public function link(int $linkId, string $accountId, BankSync $sync, Ledger $ledger): void
    {
        $this->moveOffer = null;
        $link = BankAccountLink::query()->with(['connection', 'account'])->findOrFail($linkId);
        Gate::authorize('update', $link->connection);

        if ($accountId === '') {
            $link->account()->dissociate()->save();
            $this->say("{$link->name} não alimenta mais nenhuma conta. O que já veio continua lá.");

            return;
        }

        $account = $this->user()->accounts()->whereNull('archived_at')->find((int) $accountId);

        if ($account === null) {
            $this->complain('Escolha uma das suas contas ativas.');

            return;
        }

        $taken = BankAccountLink::query()->where('account_id', $account->id)->whereKeyNot($link->id)->exists();

        if ($taken) {
            $this->complain("A conta {$account->name} já recebe outra conta do banco.");

            return;
        }

        // Another account starts from scratch: the next sync reads the whole first period again
        // (BankSync::INITIAL_DAYS), instead of only what came after the last one.
        $synced = $link->synced_through !== null;
        $previous = $link->account;
        $link->account()->associate($account);

        if ($link->isDirty('account_id')) {
            $link->synced_through = null;
        }

        // Waits for a sync that is writing to the account it fed until now.
        DB::transaction(function () use ($link, $ledger): void {
            $ledger->lockImports($link->connection->user_id);
            $link->save();
        });

        $before = $sync->broughtElsewhere($link);

        if ($before !== null) {
            $this->moveOffer = ['link' => $link->id, 'from' => $before['account']->name, 'to' => $account->name, 'count' => $before['count']];
        }

        $this->say("{$link->name} → {$account->name}. ".($synced && $link->synced_through === null
            ? 'A próxima sincronização traz os últimos '.BankSync::INITIAL_DAYS.' dias.'
                .($before === null && $previous !== null ? " O que já tinha vindo continua em {$previous->name}: se não for dela, exclua lá antes de sincronizar." : '')
            : 'Os lançamentos chegam na próxima sincronização.'));
    }

    /** The entries that came before follow the bank account to the one it feeds now. */
    public function moveImported(BankSync $sync, Ledger $ledger): void
    {
        $link = BankAccountLink::query()->with(['connection', 'account'])->findOrFail($this->moveOffer['link'] ?? 0);
        Gate::authorize('update', $link->connection);

        $from = $this->moveOffer['from'] ?? '';
        $this->moveOffer = null;
        $before = $sync->broughtElsewhere($link);

        if ($before === null || $link->account === null) {
            $this->complain("Nada foi movido: uma sincronização já trouxe os lançamentos para a conta nova. Exclua os repetidos em {$from}.");

            return;
        }

        try {
            $moved = $ledger->moveImported($before['account'], $link->account, $before['batches']);
        } catch (InvalidEntry $e) {
            $this->complain($e->getMessage());

            return;
        }

        $left = Transaction::query()->where('account_id', $before['account']->id)->whereIn('import_batch_id', $before['batches'])->count();

        $this->say(($moved === 1 ? '1 lançamento foi' : "{$moved} lançamentos foram")." de {$before['account']->name} para {$link->account->name}. ".($left === 0
            ? 'A próxima sincronização não repete nenhum.'
            : ($left === 1 ? '1 repetido continua' : "{$left} repetidos continuam")." em {$before['account']->name}: exclua de lá."));
    }

    /** Also by Esc or a click outside: the person learns what happens next either way. */
    public function keepImported(): void
    {
        if ($this->moveOffer === null) {
            return;
        }

        ['from' => $from, 'to' => $to] = $this->moveOffer;
        $this->moveOffer = null;
        $this->say("Os lançamentos ficaram em {$from}. A próxima sincronização traz de novo os mesmos dias para {$to}: exclua os repetidos de uma das contas.");
    }

    /** The payment in the card is the expense of the bank account a sync matched it with: one transfer. */
    public function joinCardPayment(int $id, Ledger $ledger): void
    {
        $pending = $this->findPending($id);

        if ($pending === null) {
            $this->complain('Este pagamento já foi resolvido em outra tela.');

            return;
        }

        // Under the lock of the imports, as leaving it apart: another page may have just done so.
        $joined = DB::transaction(function () use ($pending, $ledger): ?bool {
            $ledger->lockImports($pending->connection->user_id);

            if (! PendingCardJoin::query()->whereKey($pending->id)->whereNull('dismissed_at')->exists()) {
                return null;
            }

            $joined = $ledger->joinCardPayment($pending->credit, $pending->expense_id);
            PendingCardJoin::query()->whereKey($pending->id)->whereNull('dismissed_at')->delete();

            return $joined;
        });

        if ($joined === null) {
            $this->complain('Este pagamento já foi resolvido em outra tela.');

            return;
        }

        if (! $joined && $this->joinedTogether($pending)) {
            $this->complain('Este pagamento já foi resolvido em outra tela.');

            return;
        }

        if (! $joined) {
            $this->complain('Nada foi juntado: o pagamento ou a despesa mudou desde a sincronização. Confira os dois na lista de lançamentos.');

            return;
        }

        $this->say("Juntados: \"{$pending->expense->description}\" de {$pending->expense->account->name} virou a transferência que pagou {$pending->credit->account->name}. Para desfazer, abra o lançamento e escolha \"Não é, voltar a ser despesa\".");
    }

    /**
     * Not the same money: both stay as they came, and no sync asks again. When another expense
     * of the same amount may be this payment, it is the next one to confirm.
     */
    public function keepCardPaymentApart(int $id, Ledger $ledger): void
    {
        $pending = $this->findPending($id);

        if ($pending === null) {
            $this->complain('Este pagamento já foi resolvido em outra tela.');

            return;
        }

        // Under the lock of the imports: a sync writing pairs meanwhile must see this one apart.
        $next = DB::transaction(function () use ($pending, $ledger): Transaction|false|null {
            $ledger->lockImports($pending->connection->user_id);

            if (! PendingCardJoin::query()->whereKey($pending->id)->open()->exists()) {
                // Joined or changed meanwhile; one only left apart is kept, as it says.
                PendingCardJoin::query()->whereKey($pending->id)->whereNull('dismissed_at')->delete();

                return false;
            }

            PendingCardJoin::query()->whereKey($pending->id)->update(['dismissed_at' => now()]);

            // Not the ones already offered for this payment, nor one another payment waits with.
            $except = array_values(array_map(intval(...), PendingCardJoin::query()
                ->where('credit_id', $pending->credit_id)
                ->orWhere(fn ($query) => $query
                    ->open()
                    ->whereIn('bank_connection_id', BankConnection::query()->select('id')->where('user_id', $pending->connection->user_id)))
                ->pluck('expense_id')
                ->all()));
            $next = $ledger->anotherExpenseFor($pending->credit, $except);

            if ($next !== null) {
                PendingCardJoin::query()->insertOrIgnore([
                    'bank_connection_id' => $pending->bank_connection_id,
                    'credit_id' => $pending->credit_id,
                    'expense_id' => $next->id,
                    'created_at' => now(),
                ]);
            }

            return $next;
        });

        if ($next === false) {
            $this->complain('Este pagamento já foi resolvido em outra tela.');

            return;
        }

        $apart = "Ficaram separados: a despesa continua em {$pending->expense->account->name} e o pagamento em {$pending->credit->account->name}.";

        if ($next !== null) {
            $next->loadMissing('account');
            $this->say("{$apart} Há outra despesa do mesmo valor que pode ser este pagamento: “{$next->description}” de {$next->account->name} em {$next->occurred_on->format('d/m/Y')}. Confira abaixo.");

            return;
        }

        $this->say("{$apart} Se mudar de ideia, abra a despesa e escolha \"É pagamento de fatura\".");
    }

    public function sync(int $id): void
    {
        $connection = $this->findAuthorized($id, 'update');

        if (! $connection->status->syncs()) {
            $this->complain('Esta conexão foi encerrada. Conecte o banco de novo para voltar a sincronizar.');

            return;
        }

        SyncBankConnection::dispatch($connection);

        $this->say('Sincronização pedida. Os lançamentos novos aparecem em instantes.');
    }

    public function disconnect(int $id): void
    {
        $connection = $this->findAuthorized($id, 'delete');

        DB::transaction(function () use ($connection): void {
            $connection->forceFill(['status' => ConnectionStatus::Disconnected])->save();
            $connection->links()->update(['account_id' => null]);
        });

        $this->say('Conexão encerrada. Os lançamentos já importados continuam nas suas contas.');
    }

    /**
     * A closed connection leaves the list; what it brought stays in the accounts. Not while a
     * payment of an invoice it found waits for the person: only this page shows it.
     */
    public function archive(int $id, Ledger $ledger): void
    {
        $connection = $this->findAuthorized($id, 'delete');

        if (! $connection->isClosed()) {
            $this->complain('Desconecte o banco antes de removê-lo da lista.');

            return;
        }

        // A sync that started before the disconnect may still be writing what waits for the person.
        $waiting = DB::transaction(function () use ($connection, $ledger): int {
            $ledger->lockImports($connection->user_id);
            // Payments, not pairs: one payment may wait with two expenses.
            $waiting = $connection->pendingCardJoins()->open()->distinct()->count('credit_id');

            if ($waiting === 0) {
                $connection->forceFill(['archived_at' => now()])->save();
            }

            return $waiting;
        });

        $label = app(BankingManager::class)->label($connection->provider);

        if ($waiting > 0) {
            $this->complain(($waiting === 1 ? 'Ainda há 1 pagamento de fatura' : "Ainda há {$waiting} pagamentos de fatura")
                ." para confirmar nesta conexão. Junte ou deixe separado e então remova {$label} da lista.");

            return;
        }

        $this->say("{$label} saiu da lista. Os lançamentos que vieram dela continuam nas suas contas.");
    }

    public function render(): View
    {
        $banking = app(BankingManager::class);
        $user = $this->user();

        $connections = $user->bankConnections()
            ->whereNull('archived_at')
            ->with(['links' => fn ($query) => $query->orderBy('id')])
            ->orderByRaw('case when status = ? then 1 else 0 end', [ConnectionStatus::Disconnected->value])
            ->latest('id')
            ->get();

        $cardJoins = app(BankSync::class)->awaitingConfirmation($connections->modelKeys())->groupBy('bank_connection_id');

        // Closed ones fold away, unless they still ask the person something.
        [$closed, $shown] = $connections->partition(
            fn (BankConnection $connection): bool => $connection->isClosed() && ! $cardJoins->has($connection->id),
        );

        return view('livewire.banking.bank-connections', [
            'connections' => $shown->values(),
            'closed' => $closed->values(),
            'cardJoins' => $cardJoins,
            'accounts' => $user->accounts()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'providers' => collect($banking->providers())->mapWithKeys(fn (string $provider) => [$provider => $banking->label($provider)]),
            'banking' => $banking,
        ]);
    }

    /** Joined by a click a moment before, or by hand: credit and expense are one transfer. */
    private function joinedTogether(PendingCardJoin $pending): bool
    {
        $transfer = Transaction::query()->whereKey($pending->credit_id)->value('transfer_id');

        return $transfer !== null && Transaction::query()->whereKey($pending->expense_id)->where('transfer_id', $transfer)->exists();
    }

    private function findPending(int $id): ?PendingCardJoin
    {
        // One the person left apart is settled: a page opened before cannot join it.
        $pending = PendingCardJoin::query()->whereNull('dismissed_at')->with(['connection', 'credit.account', 'expense.account'])->find($id);

        if ($pending === null) {
            return null;
        }

        Gate::authorize('update', $pending->connection);

        return $pending;
    }

    private function findAuthorized(int $id, string $ability): BankConnection
    {
        $connection = BankConnection::query()->findOrFail($id);
        Gate::authorize($ability, $connection);

        return $connection;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
