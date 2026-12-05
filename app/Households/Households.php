<?php

namespace App\Households;

use App\Enums\HouseholdRole;
use App\Models\Account;
use App\Models\Household;
use App\Models\HouseholdInvitation;
use App\Models\HouseholdMember;
use App\Models\User;
use App\Notifications\HouseholdInvitationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Creating a household, inviting people by e-mail, accepting, leaving and sharing accounts.
 * Every change of membership happens inside a database transaction, and leaving also
 * stops sharing the accounts of the person who left.
 */
class Households
{
    public function __construct(private readonly HouseholdAccess $access) {}

    public function create(User $owner, string $name): Household
    {
        return DB::transaction(function () use ($owner, $name): Household {
            if ($this->access->membership($owner) !== null) {
                throw HouseholdError::alreadyInHousehold();
            }

            $household = new Household(['name' => Str::squish($name)]);
            $household->owner()->associate($owner)->save();
            $this->join($household, $owner, HouseholdRole::Owner);

            return $household;
        });
    }

    /**
     * Sends an invitation link to the address and returns the plain token (only its hash
     * is stored). A new invitation to the same address replaces the pending one.
     */
    public function invite(User $inviter, string $email, HouseholdRole $role): string
    {
        $household = $this->ownedBy($inviter);
        $email = Str::lower(trim($email));

        if (! in_array($role, HouseholdRole::invitable(), true)) {
            throw HouseholdError::onlyOwner();
        }

        if ($household->members()->whereHas('user', fn ($query) => $query->whereRaw('lower(email) = ?', [$email]))->exists()) {
            throw HouseholdError::alreadyMember();
        }

        $token = Str::random(48);

        DB::transaction(function () use ($household, $inviter, $email, $role, $token): void {
            $household->invitations()->where('email', $email)->whereNull('accepted_at')->delete();

            $invitation = new HouseholdInvitation([
                'email' => $email,
                'role' => $role,
                'expires_at' => now()->addDays(HouseholdInvitation::DAYS_VALID),
            ]);
            $invitation->forceFill(['token_hash' => HouseholdInvitation::hashToken($token)]);
            $invitation->household()->associate($household);
            $invitation->inviter()->associate($inviter);
            $invitation->save();
        });

        Notification::route('mail', $email)->notify(new HouseholdInvitationSent($household->name, $inviter->name, $role, $token));

        return $token;
    }

    /**
     * The invitation behind a link, if it can still be used.
     */
    public function pendingInvitation(string $token): ?HouseholdInvitation
    {
        return HouseholdInvitation::query()
            ->pending()
            ->where('token_hash', HouseholdInvitation::hashToken($token))
            ->first();
    }

    public function accept(User $user, string $token): Household
    {
        return DB::transaction(function () use ($user, $token): Household {
            $invitation = HouseholdInvitation::query()
                ->pending()
                ->where('token_hash', HouseholdInvitation::hashToken($token))
                ->lockForUpdate()
                ->first() ?? throw HouseholdError::invalidInvitation();

            if (Str::lower($user->email) !== $invitation->email) {
                throw HouseholdError::wrongRecipient();
            }

            if ($this->access->membership($user) !== null) {
                throw HouseholdError::alreadyInHousehold();
            }

            $household = Household::query()->findOrFail($invitation->household_id);
            $this->join($household, $user, $invitation->role);
            $invitation->forceFill(['accepted_at' => now()])->save();

            return $household;
        });
    }

    public function cancelInvitation(User $owner, int $invitationId): void
    {
        $this->ownedBy($owner)->invitations()->whereKey($invitationId)->whereNull('accepted_at')->delete();
    }

    public function changeRole(User $owner, int $memberId, HouseholdRole $role): void
    {
        if (! in_array($role, HouseholdRole::invitable(), true)) {
            throw HouseholdError::onlyOwner();
        }

        $member = $this->ownedBy($owner)->members()->whereKey($memberId)->where('user_id', '!=', $owner->id)->firstOrFail();
        $member->update(['role' => $role]);
    }

    public function remove(User $owner, int $memberId): void
    {
        $member = $this->ownedBy($owner)->members()->whereKey($memberId)->where('user_id', '!=', $owner->id)->firstOrFail();

        DB::transaction(fn () => $this->detach($member));
    }

    public function leave(User $user): void
    {
        $member = $this->access->membership($user) ?? throw HouseholdError::notInHousehold();

        if ($member->role === HouseholdRole::Owner) {
            throw HouseholdError::ownerCannotLeave();
        }

        DB::transaction(fn () => $this->detach($member));
    }

    /**
     * Ends the household: every account goes back to private and the invitations die.
     */
    public function dissolve(User $owner): void
    {
        $household = $this->ownedBy($owner);

        DB::transaction(function () use ($household): void {
            $household->accounts()->update(['household_id' => null]);
            $household->delete();
        });
    }

    public function share(User $user, Account $account, bool $shared): void
    {
        if ($account->user_id !== $user->id) {
            throw HouseholdError::notYourAccount();
        }

        $member = $this->access->membership($user);

        if ($shared && $member === null) {
            throw HouseholdError::notInHousehold();
        }

        $account->forceFill(['household_id' => $shared ? $member?->household_id : null])->save();
    }

    private function ownedBy(User $user): Household
    {
        $member = $this->access->membership($user);

        if ($member === null || $member->role !== HouseholdRole::Owner) {
            throw HouseholdError::onlyOwner();
        }

        return Household::query()->findOrFail($member->household_id);
    }

    private function join(Household $household, User $user, HouseholdRole $role): void
    {
        $member = new HouseholdMember(['role' => $role]);
        $member->household()->associate($household);
        $member->user()->associate($user);
        $member->save();
    }

    private function detach(HouseholdMember $member): void
    {
        Account::query()
            ->where('user_id', $member->user_id)
            ->where('household_id', $member->household_id)
            ->update(['household_id' => null]);

        $member->delete();
    }
}
