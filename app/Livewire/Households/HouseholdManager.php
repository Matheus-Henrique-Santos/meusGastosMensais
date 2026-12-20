<?php

namespace App\Livewire\Households;

use App\Enums\HouseholdRole;
use App\Finance\AccountBalances;
use App\Households\HouseholdAccess;
use App\Households\HouseholdError;
use App\Households\Households;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\Account;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * The household: who is in it and with which role, invitations, which of the person's
 * accounts the household sees, and the accounts others shared with them.
 */
class HouseholdManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public string $name = '';

    public string $inviteEmail = '';

    public string $inviteRole = 'member';

    public function createHousehold(Households $households): void
    {
        $this->validate(['name' => ['required', 'string', 'max:60']], ['name.*' => 'Dê um nome à família (até 60 caracteres).']);

        $this->attempt(function () use ($households): void {
            $household = $households->create($this->user(), $this->name);
            $this->name = '';
            $this->say("Família {$household->name} criada. Convide quem vai compartilhar as contas com você.");
        });
    }

    public function invite(Households $households): void
    {
        $this->validate([
            'inviteEmail' => ['required', 'email', 'max:255', Rule::notIn([$this->user()->email])],
            'inviteRole' => ['required', Rule::in(array_map(fn (HouseholdRole $role): string => $role->value, HouseholdRole::invitable()))],
        ], [
            'inviteEmail.not_in' => 'Esse é o seu e-mail.',
            'inviteEmail.*' => 'Informe um e-mail válido.',
            'inviteRole.*' => 'Escolha o papel.',
        ]);

        $this->attempt(function () use ($households): void {
            $households->invite($this->user(), $this->inviteEmail, HouseholdRole::from($this->inviteRole));
            $this->say("Convite enviado para {$this->inviteEmail}. Ele vale por 7 dias.");
            $this->inviteEmail = '';
        });
    }

    public function cancelInvitation(int $id, Households $households): void
    {
        $this->attempt(function () use ($id, $households): void {
            $households->cancelInvitation($this->user(), $id);
            $this->say('Convite cancelado.');
        });
    }

    public function changeRole(int $memberId, string $role, Households $households): void
    {
        $this->attempt(function () use ($memberId, $role, $households): void {
            $households->changeRole($this->user(), $memberId, HouseholdRole::tryFrom($role) ?? HouseholdRole::Owner);
            $this->say('Papel atualizado.');
        });
    }

    public function removeMember(int $memberId, Households $households): void
    {
        $this->attempt(function () use ($memberId, $households): void {
            $households->remove($this->user(), $memberId);
            $this->say('Pessoa removida. Ela perdeu o acesso às contas da família na hora.');
        });
    }

    public function leave(Households $households): void
    {
        $this->attempt(function () use ($households): void {
            $households->leave($this->user());
            $this->say('Você saiu da família. Suas contas voltaram a ser só suas.');
        });
    }

    public function dissolve(Households $households): void
    {
        $this->attempt(function () use ($households): void {
            $households->dissolve($this->user());
            $this->say('Família encerrada. Todas as contas voltaram a ser privadas.');
        });
    }

    public function toggleShare(int $accountId, Households $households): void
    {
        $account = Account::query()->where('user_id', $this->user()->id)->findOrFail($accountId);

        $this->attempt(function () use ($account, $households): void {
            $households->share($this->user(), $account, ! $account->isShared());
            $this->say($account->isShared() ? "{$account->name} agora é vista pela família." : "{$account->name} voltou a ser só sua.");
        });
    }

    public function render(HouseholdAccess $access, AccountBalances $balances): View
    {
        $user = $this->user();
        $membership = $access->membership($user);
        $household = $membership !== null ? Household::query()->find($membership->household_id) : null;
        $shared = $household !== null ? $access->sharedWith($user)->with('user:id,name')->get() : collect();

        return view('livewire.households.household-manager', [
            'household' => $household,
            'role' => $membership?->role,
            'members' => $household?->members()->with('user:id,name,email')->orderBy('created_at')->get() ?? collect(),
            'invitations' => $membership?->role === HouseholdRole::Owner ? $household?->invitations()->pending()->latest()->get() ?? collect() : collect(),
            'myAccounts' => $user->accounts()->whereNull('archived_at')->orderBy('name')->get(),
            'sharedWithMe' => $shared,
            'balances' => $balances->ofAccounts($shared->map(fn (Account $account): int => $account->id)->all()),
            'roles' => HouseholdRole::invitable(),
        ]);
    }

    private function attempt(callable $action): void
    {
        try {
            $action();
        } catch (HouseholdError $e) {
            $this->complain($e->getMessage());
        }
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
