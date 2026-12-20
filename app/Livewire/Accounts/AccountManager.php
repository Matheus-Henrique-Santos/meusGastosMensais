<?php

namespace App\Livewire\Accounts;

use App\Enums\AccountType;
use App\Finance\AccountBalances;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\AccountForm;
use App\Models\Account;
use App\Models\CreditCardInvoice;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Lists the user's accounts and creates/edits them in a modal. Every action looks the
 * account up and authorizes it again: Livewire actions are separate requests and the
 * id arrives from the browser.
 */
class AccountManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public AccountForm $form;

    public bool $showModal = false;

    #[Url(as: 'arquivadas')]
    public bool $showArchived = false;

    public function create(): void
    {
        $this->form->blank();
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $this->form->edit($this->findAuthorized($id, 'update'));
        $this->showModal = true;
    }

    public function save(): void
    {
        if ($this->form->account !== null) {
            Gate::authorize('update', $this->form->account);
        }

        $isNew = $this->form->account === null;
        $account = $this->form->persist($this->user());

        $this->closeModal();
        $this->say($isNew ? "Conta \"{$account->name}\" criada." : "Conta \"{$account->name}\" atualizada.");
    }

    public function archive(int $id): void
    {
        $account = $this->findAuthorized($id, 'update');
        $account->archived_at = now();
        $account->save();

        $this->say("Conta \"{$account->name}\" arquivada. Ela continua no histórico.");
    }

    public function restore(int $id): void
    {
        $account = $this->findAuthorized($id, 'update');
        $account->archived_at = null;
        $account->save();

        $this->say("Conta \"{$account->name}\" reativada.");
    }

    public function delete(int $id): void
    {
        $account = $this->findAuthorized($id, 'delete');

        if ($account->transactions()->exists()) {
            $this->complain("A conta \"{$account->name}\" tem lançamentos. Arquive-a para tirá-la das listas sem perder o histórico.");

            return;
        }

        // With no transactions left, its empty invoices and import history go with it
        // (both restrict the delete at the database level).
        DB::transaction(function () use ($account): void {
            CreditCardInvoice::query()->where('account_id', $account->id)->delete();
            ImportBatch::query()->where('account_id', $account->id)->delete();
            $account->delete();
        });

        $this->say("Conta \"{$account->name}\" excluída.");
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->form->blank();
    }

    public function render(): View
    {
        $accounts = $this->user()->accounts()
            ->when(! $this->showArchived, fn ($query) => $query->whereNull('archived_at'))
            ->orderByRaw('archived_at is not null')
            ->orderBy('name')
            ->get();

        return view('livewire.accounts.account-manager', [
            'accounts' => $accounts,
            'balances' => app(AccountBalances::class)->for($this->user()),
            'archivedCount' => $this->user()->accounts()->whereNotNull('archived_at')->count(),
            'types' => AccountType::options(),
        ]);
    }

    private function findAuthorized(int $id, string $ability): Account
    {
        $account = Account::query()->findOrFail($id);
        Gate::authorize($ability, $account);

        return $account;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
