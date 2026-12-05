<?php

use App\Enums\HouseholdRole;
use App\Households\HouseholdError;
use App\Households\Households;
use App\Models\Account;
use App\Models\Household;
use App\Models\HouseholdInvitation;
use App\Models\HouseholdMember;
use App\Models\User;
use App\Notifications\HouseholdInvitationSent;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->households = app(Households::class);
    $this->owner = User::factory()->create(['name' => 'Ana']);
    $this->guest = User::factory()->create(['email' => 'bruno@example.com']);
});

it('creates a household with its creator as the single owner', function () {
    $household = $this->households->create($this->owner, '  Casa   da Ana ');

    expect($household->name)->toBe('Casa da Ana')
        ->and(HouseholdMember::query()->sole()->only(['user_id', 'household_id']))->toBe(['user_id' => $this->owner->id, 'household_id' => $household->id])
        ->and(HouseholdMember::query()->sole()->role)->toBe(HouseholdRole::Owner);

    expect(fn () => $this->households->create($this->owner, 'Outra'))->toThrow(HouseholdError::class, 'Você já faz parte de uma família');
});

it('e-mails an invitation whose token is stored only as a hash', function () {
    $this->households->create($this->owner, 'Casa');

    $token = $this->households->invite($this->owner, ' Bruno@Example.com ', HouseholdRole::Member);

    $invitation = HouseholdInvitation::query()->sole();
    expect($invitation->email)->toBe('bruno@example.com')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->token_hash)->not->toContain($token)
        ->and($invitation->expires_at->toDateString())->toBe(now()->addDays(7)->toDateString());

    Notification::assertSentTo(new AnonymousNotifiable, HouseholdInvitationSent::class,
        fn (HouseholdInvitationSent $sent, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'bruno@example.com' && $sent->token === $token);
});

it('replaces a pending invitation to the same address', function () {
    $this->households->create($this->owner, 'Casa');
    $first = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);
    $second = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Viewer);

    expect(HouseholdInvitation::query()->count())->toBe(1)
        ->and($this->households->pendingInvitation($first))->toBeNull()
        ->and($this->households->pendingInvitation($second)?->role)->toBe(HouseholdRole::Viewer);
});

it('lets only the owner invite, and never as owner or someone already inside', function () {
    $this->households->create($this->owner, 'Casa');
    $token = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);
    $this->households->accept($this->guest, $token);

    expect(fn () => $this->households->invite($this->guest, 'carla@example.com', HouseholdRole::Member))->toThrow(HouseholdError::class, 'Só o responsável')
        ->and(fn () => $this->households->invite($this->owner, 'carla@example.com', HouseholdRole::Owner))->toThrow(HouseholdError::class)
        ->and(fn () => $this->households->invite($this->owner, 'BRUNO@example.com', HouseholdRole::Viewer))->toThrow(HouseholdError::class, 'já faz parte');
});

it('accepts an invitation once, for the address it was sent to', function () {
    $household = $this->households->create($this->owner, 'Casa');
    $token = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Viewer);

    $intruder = User::factory()->create(['email' => 'carla@example.com']);
    expect(fn () => $this->households->accept($intruder, $token))->toThrow(HouseholdError::class, 'outro e-mail');

    expect($this->households->accept($this->guest, $token)->id)->toBe($household->id);
    expect(HouseholdMember::query()->where('user_id', $this->guest->id)->sole()->role)->toBe(HouseholdRole::Viewer);

    expect(fn () => $this->households->accept($this->guest, $token))->toThrow(HouseholdError::class, 'não vale mais');
});

it('refuses expired, unknown and cancelled invitations', function () {
    $this->households->create($this->owner, 'Casa');
    $token = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);

    $this->travel(7)->days();
    $this->travel(1)->minutes();
    expect(fn () => $this->households->accept($this->guest, $token))->toThrow(HouseholdError::class, 'não vale mais')
        ->and(fn () => $this->households->accept($this->guest, 'nao-existe'))->toThrow(HouseholdError::class, 'não vale mais');

    $fresh = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);
    $this->households->cancelInvitation($this->owner, HouseholdInvitation::query()->sole()->id);
    expect(fn () => $this->households->accept($this->guest, $fresh))->toThrow(HouseholdError::class, 'não vale mais');
});

it('does not let someone in another household accept', function () {
    $this->households->create($this->owner, 'Casa');
    $token = $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member);
    $this->households->create($this->guest, 'Casa do Bruno');

    expect(fn () => $this->households->accept($this->guest, $token))->toThrow(HouseholdError::class, 'Você já faz parte');
});

it('stops sharing the accounts of whoever leaves or is removed', function () {
    $household = $this->households->create($this->owner, 'Casa');
    $this->households->accept($this->guest, $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member));
    $ownersAccount = Account::factory()->for($this->owner)->create();
    $guestsAccount = Account::factory()->for($this->guest)->create();
    $this->households->share($this->owner, $ownersAccount, true);
    $this->households->share($this->guest, $guestsAccount, true);

    expect(fn () => $this->households->leave($this->owner))->toThrow(HouseholdError::class, 'O responsável não sai');

    $this->households->leave($this->guest);

    expect($guestsAccount->fresh()->household_id)->toBeNull()
        ->and($ownersAccount->fresh()->household_id)->toBe($household->id)
        ->and(HouseholdMember::query()->where('user_id', $this->guest->id)->exists())->toBeFalse();

    $this->households->accept($this->guest, $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member));
    $this->households->share($this->guest, $guestsAccount, true);
    $this->households->remove($this->owner, HouseholdMember::query()->where('user_id', $this->guest->id)->sole()->id);

    expect($guestsAccount->fresh()->household_id)->toBeNull();
});

it('shares only the person\'s own accounts, and dissolving makes every account private again', function () {
    $this->households->create($this->owner, 'Casa');
    $account = Account::factory()->for($this->owner)->create();
    $someoneElses = Account::factory()->for($this->guest)->create();

    expect(fn () => $this->households->share($this->owner, $someoneElses, true))->toThrow(HouseholdError::class, 'Só quem é dono')
        ->and(fn () => $this->households->share($this->guest, $someoneElses, true))->toThrow(HouseholdError::class, 'Crie uma família');

    $this->households->share($this->owner, $account, true);
    $this->households->dissolve($this->owner);

    expect($account->fresh()->household_id)->toBeNull()
        ->and(Household::query()->count())->toBe(0)
        ->and(HouseholdMember::query()->count())->toBe(0);
});

it('changes the role of a member but never makes a second owner', function () {
    $this->households->create($this->owner, 'Casa');
    $this->households->accept($this->guest, $this->households->invite($this->owner, 'bruno@example.com', HouseholdRole::Member));
    $member = HouseholdMember::query()->where('user_id', $this->guest->id)->sole();

    $this->households->changeRole($this->owner, $member->id, HouseholdRole::Viewer);
    expect($member->fresh()->role)->toBe(HouseholdRole::Viewer);

    expect(fn () => $this->households->changeRole($this->owner, $member->id, HouseholdRole::Owner))->toThrow(HouseholdError::class)
        ->and(fn () => $this->households->changeRole($this->guest, $member->id, HouseholdRole::Member))->toThrow(HouseholdError::class, 'Só o responsável');
});
