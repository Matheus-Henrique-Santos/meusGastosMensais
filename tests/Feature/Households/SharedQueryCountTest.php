<?php

use App\Api\IssueApiToken;
use App\Enums\ApiAbility;
use App\Enums\HouseholdRole;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Households\Households;
use App\Livewire\Households\SharedAccount;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00'));
    Notification::fake();
    $this->user = User::factory()->create(['name' => 'Ana']);
});

function sharedEntry(User $user, Account $account, string $amount, ?User $actor = null): Transaction
{
    return app(Ledger::class)->save($user, new Entry(TransactionType::Expense, Money::parse($amount), CarbonImmutable::today(), 'Compra', $account->id), null, $actor);
}

it('lists API accounts in a fixed number of queries, whatever the shared accounts', function () {
    $households = app(Households::class);
    $owner = User::factory()->create(['email' => 'dona@example.com']);
    $households->create($owner, 'Casa');
    $households->accept($this->user, $households->invite($owner, $this->user->email, HouseholdRole::Member));
    $token = app(IssueApiToken::class)->handle($this->user, 'Teste', [ApiAbility::AccountsRead], 30)->plainTextToken;

    $queries = function (int $shared) use ($households, $owner, $token): int {
        Account::factory()->count($shared)->for($owner)->create()->each(fn (Account $account) => $households->share($owner, $account, true));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($token)->getJson('/api/v1/accounts')->assertOk()->assertJsonPath('data.0.household_role', 'member');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // The first request also warms up things unrelated to the list (token, limiter).
    $this->withToken($token)->getJson('/api/v1/accounts')->assertOk();

    expect($queries(1))->toBe($queries(4));
});

it('decides which shared entries the member may delete without a query per entry', function () {
    $households = app(Households::class);
    $owner = User::factory()->create(['email' => 'dona@example.com']);
    $households->create($owner, 'Casa');
    $households->accept($this->user, $households->invite($owner, $this->user->email, HouseholdRole::Member));
    $account = Account::factory()->for($owner)->create();
    $households->share($owner, $account, true);
    $theirs = sharedEntry($owner, $account, '200,00');

    $queries = function (int $entries) use ($owner, $account): int {
        foreach (range(1, $entries) as $entry) {
            sharedEntry($owner, $account, '1,00', $this->user);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($this->user)->test(SharedAccount::class, ['accountId' => $account->id])
            ->assertViewHas('deletable', fn (array $keys) => count($keys) === Transaction::query()->where('created_by', $this->user->id)->count());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    Livewire::actingAs($this->user)->test(SharedAccount::class, ['accountId' => $account->id]);

    expect($queries(1))->toBe($queries(6));

    Livewire::actingAs($this->user)->test(SharedAccount::class, ['accountId' => $account->id])
        ->assertViewHas('deletable', fn (array $keys) => ! in_array($theirs->id, $keys, true));
});
