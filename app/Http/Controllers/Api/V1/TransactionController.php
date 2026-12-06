<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TransactionType;
use App\Finance\InvalidEntry;
use App\Finance\Ledger;
use App\Http\Requests\Api\StoreTransactionRequest;
use App\Http\Resources\V1\TransactionResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransactionController extends ApiController
{
    /**
     * The month's transactions, newest first. Without account_id: the person's own; with
     * it, that account's, which may be one shared by the household.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'account_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(TransactionType::class)],
            'status' => ['nullable', Rule::in(['paid', 'pending'])],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $this->user($request);
        $month = $this->month($filters['month'] ?? null);
        $status = $filters['status'] ?? null;
        $query = Transaction::query()->whereBetween('occurred_on', [$month->toDateString(), $month->endOfMonth()->toDateString()]);

        if (isset($filters['account_id'])) {
            $account = Account::query()->findOrFail((int) $filters['account_id']);
            Gate::authorize('viewShared', $account);
            $query->where('account_id', $account->id);
        } else {
            $query->where('user_id', $user->id);
        }

        $transactions = $query
            ->when($filters['category_id'] ?? null, function (Builder $query, int|string $id): void {
                // A parent category also brings its subcategories.
                $query->whereIn('category_id', Category::query()->select('id')->where(fn (Builder $inner) => $inner->whereKey((int) $id)->orWhere('parent_id', (int) $id)));
            })
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($status !== null, fn (Builder $query) => $query->where('paid', $status === 'paid'))
            ->with(['category:id,name', 'creator:id,name'])
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return TransactionResource::collection($transactions);
    }

    public function show(Transaction $transaction): TransactionResource
    {
        Gate::authorize('viewShared', Account::query()->findOrFail($transaction->account_id));

        return new TransactionResource($transaction->load(['category:id,name', 'creator:id,name']));
    }

    /**
     * Records through the Ledger, like the app. In an account shared by the household the
     * entry goes on the owner's books, with the token's owner as who typed it in.
     */
    public function store(StoreTransactionRequest $request, Ledger $ledger): JsonResponse
    {
        $user = $this->user($request);
        $entry = $request->entry();
        $account = Account::query()->find($entry->accountId);
        $owner = $user;

        if ($account !== null && $account->user_id !== $user->id && Gate::inspect('viewShared', $account)->allowed()) {
            Gate::authorize('record', $account);

            if ($entry->type === TransactionType::Transfer) {
                throw ValidationException::withMessages(['type' => 'Em contas compartilhadas, lance só receitas e despesas.']);
            }

            $owner = $account->user()->firstOrFail();
        }

        try {
            $transaction = $ledger->save($owner, $entry, actor: $user);
        } catch (InvalidEntry $e) {
            throw ValidationException::withMessages([match ($e->field) {
                'accountId' => 'account_id',
                'toAccountId' => 'to_account_id',
                'categoryId' => 'category_id',
                'amount' => 'amount',
                'invoiceId' => 'invoice_id',
                default => 'type',
            } => $e->getMessage()]);
        }

        return (new TransactionResource($transaction->load(['category:id,name', 'creator:id,name'])))
            ->response()
            ->setStatusCode(201);
    }
}
