<?php

use App\Enums\CategoryKind;
use App\Enums\HouseholdRole;
use App\Enums\TransactionType;
use App\Finance\AccountBalances;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Households\Households;
use App\Models\Account;
use App\Models\Category;
use App\Models\HouseholdMember;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->households = app(Households::class);
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create(['email' => 'membro@example.com']);
    $this->viewer = User::factory()->create(['email' => 'leitor@example.com']);
    $this->stranger = User::factory()->create();

    $this->households->create($this->owner, 'Casa');
    $this->households->accept($this->member, $this->households->invite($this->owner, 'membro@example.com', HouseholdRole::Member));
    $this->households->accept($this->viewer, $this->households->invite($this->owner, 'leitor@example.com', HouseholdRole::Viewer));

    $this->shared = Account::factory()->for($this->owner)->create(['opening_balance' => Money::parse('1.000,00')]);
    $this->private = Account::factory()->for($this->owner)->create();
    $this->households->share($this->owner, $this->shared, true);
    $this->groceries = Category::factory()->for($this->owner)->create(['kind' => CategoryKind::Expense]);
});

function sharedExpense(Account $account, ?int $categoryId = null, string $amount = '150,00'): Entry
{
    return new Entry(TransactionType::Expense, Money::parse($amount), CarbonImmutable::today(), 'Mercado', $account->id, $categoryId);
}

it('lets the household see a shared account but not the owner\'s private ones', function () {
    foreach ([$this->owner, $this->member, $this->viewer] as $user) {
        expect(Gate::forUser($user)->inspect('viewShared', $this->shared)->allowed())->toBeTrue();
    }

    expect(Gate::forUser($this->member)->inspect('viewShared', $this->private)->status())->toBe(404)
        ->and(Gate::forUser($this->stranger)->inspect('viewShared', $this->shared)->status())->toBe(404);
});

it('keeps the owner-only screens closed to the household', function () {
    expect(Gate::forUser($this->member)->inspect('view', $this->shared)->status())->toBe(404)
        ->and(Gate::forUser($this->member)->inspect('update', $this->shared)->status())->toBe(404);
});

it('lets members record but not read-only people', function () {
    expect(Gate::forUser($this->member)->allows('record', $this->shared))->toBeTrue()
        ->and(Gate::forUser($this->viewer)->inspect('record', $this->shared)->status())->toBe(403)
        ->and(Gate::forUser($this->viewer)->inspect('record', $this->shared)->message())->toBe('Seu acesso a esta conta é somente leitura.')
        ->and(Gate::forUser($this->member)->inspect('record', $this->private)->status())->toBe(404);
});

it('records a member\'s entry on the owner\'s books, remembering who typed it in', function () {
    $transaction = app(Ledger::class)->save($this->owner, sharedExpense($this->shared, $this->groceries->id), actor: $this->member);

    expect([$transaction->user_id, $transaction->created_by, $transaction->amount->cents])->toBe([$this->owner->id, $this->member->id, -15000])
        ->and(app(AccountBalances::class)->for($this->owner)[$this->shared->id]->cents)->toBe(85000);

    $ownEntry = app(Ledger::class)->save($this->owner, sharedExpense($this->shared));
    expect($ownEntry->created_by)->toBe($this->owner->id);
});

it('lets members delete only what they typed in', function () {
    $ledger = app(Ledger::class);
    $theirs = $ledger->save($this->owner, sharedExpense($this->shared), actor: $this->member);
    $owners = $ledger->save($this->owner, sharedExpense($this->shared));

    expect(Gate::forUser($this->member)->allows('deleteShared', $theirs))->toBeTrue()
        ->and(Gate::forUser($this->member)->inspect('deleteShared', $owners)->status())->toBe(403)
        ->and(Gate::forUser($this->viewer)->inspect('deleteShared', $theirs)->status())->toBe(403)
        ->and(Gate::forUser($this->stranger)->inspect('deleteShared', $theirs)->status())->toBe(404)
        ->and(Gate::forUser($this->owner)->allows('deleteShared', $theirs))->toBeTrue();
});

it('revokes access at once when someone is removed or the account stops being shared', function () {
    $this->households->remove($this->owner, HouseholdMember::query()->where('user_id', $this->member->id)->sole()->id);

    expect(Gate::forUser($this->member)->inspect('viewShared', $this->shared)->status())->toBe(404)
        ->and(Gate::forUser($this->member)->inspect('record', $this->shared)->status())->toBe(404);

    $this->households->share($this->owner, $this->shared, false);

    expect(Gate::forUser($this->viewer)->inspect('viewShared', $this->shared)->status())->toBe(404);
});

it('does not let a member of another household in through a shared account', function () {
    $this->households->create($this->stranger, 'Outra casa');

    expect(Gate::forUser($this->stranger)->inspect('viewShared', $this->shared)->status())->toBe(404);
});
