<?php

namespace App\Livewire\Banking;

use App\Banking\BankingManager;
use App\Banking\BankSync;
use App\Banking\ProviderUnavailable;
use App\Enums\ConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\BankAccountLink;
use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Connections to account aggregators: connect, choose which of the person's accounts
 * each external account feeds, sync on demand and disconnect. Movements already
 * brought in stay when a connection or link is removed.
 */
class BankConnections extends Component
{
    use ShowsFeedback;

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

    public function link(int $linkId, string $accountId): void
    {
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

        $link->save();

        $this->say("{$link->name} → {$account->name}. ".($synced && $link->synced_through === null
            ? 'A próxima sincronização traz os últimos '.BankSync::INITIAL_DAYS.' dias.'
                .($previous !== null ? " O que já tinha vindo continua em {$previous->name}: se não for dela, exclua lá antes de sincronizar." : '')
            : 'Os lançamentos chegam na próxima sincronização.'));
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

    public function render(): View
    {
        $banking = app(BankingManager::class);
        $user = $this->user();

        return view('livewire.banking.bank-connections', [
            'connections' => $user->bankConnections()
                ->with(['links' => fn ($query) => $query->orderBy('id')])
                ->orderByRaw('case when status = ? then 1 else 0 end', [ConnectionStatus::Disconnected->value])
                ->latest('id')
                ->get(),
            'accounts' => $user->accounts()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'providers' => collect($banking->providers())->mapWithKeys(fn (string $provider) => [$provider => $banking->label($provider)]),
            'banking' => $banking,
        ]);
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
