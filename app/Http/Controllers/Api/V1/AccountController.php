<?php

namespace App\Http\Controllers\Api\V1;

use App\Finance\AccountBalances;
use App\Households\HouseholdAccess;
use App\Http\Resources\V1\AccountResource;
use App\Models\Account;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AccountController extends ApiController
{
    public function __construct(
        private readonly AccountBalances $balances,
        private readonly HouseholdAccess $access,
    ) {}

    /**
     * The person's accounts followed by those their household shared with them.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['archived' => ['nullable', 'boolean']]);
        $user = $this->user($request);
        $withArchived = (bool) ($filters['archived'] ?? false);

        $own = $user->accounts()->when(! $withArchived, fn ($query) => $query->whereNull('archived_at'))->orderBy('name')->get();
        $shared = $this->access->sharedWith($user)->when(! $withArchived, fn ($query) => $query->whereNull('archived_at'))->get();
        $accounts = $own->concat($shared);
        $balances = $this->balances->ofAccounts($accounts->map(fn (Account $account): int => $account->id)->all());
        $membership = $shared->isEmpty() ? null : $this->access->membership($user);

        return response()->json([
            'data' => $accounts->map(fn (Account $account): AccountResource => new AccountResource(
                $account,
                $balances[$account->id] ?? $account->opening_balance,
                $this->access->roleVia($membership, $user, $account),
            ))->all(),
        ]);
    }

    public function show(Request $request, Account $account): AccountResource
    {
        Gate::authorize('viewShared', $account);

        return new AccountResource(
            $account,
            $this->balances->ofAccounts([$account->id])[$account->id] ?? $account->opening_balance,
            $this->access->roleOver($this->user($request), $account),
        );
    }
}
