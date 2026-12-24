<?php

namespace App\Models;

use App\Casts\AsMoney;
use App\Enums\TransactionType;
use App\Support\Money;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One movement of money in one account. Writes go through App\Finance\Ledger, which
 * keeps the sign, the category kind and both legs of a transfer consistent.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $created_by
 * @property int $account_id
 * @property int|null $category_id
 * @property int|null $category_before_join_id
 * @property TransactionType $type
 * @property Money $amount
 * @property Carbon $occurred_on
 * @property string $description
 * @property bool $paid
 * @property string|null $transfer_id
 * @property int|null $import_batch_id
 * @property string|null $import_key
 * @property int|null $recurring_id
 * @property int|null $invoice_id
 * @property bool $invoice_payment
 * @property string|null $installment_group
 * @property int|null $installment_number
 * @property int|null $installment_count
 * @property string|null $refund_of
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read User|null $creator
 * @property-read Account $account
 * @property-read Category|null $category
 * @property-read ImportBatch|null $importBatch
 * @property-read CreditCardInvoice|null $invoice
 * @property-read RecurringTransaction|null $recurring
 */
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory;

    protected $fillable = ['type', 'amount', 'occurred_on', 'description', 'paid'];

    protected $attributes = [
        'invoice_payment' => false,
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who typed it in (the owner or someone of the household); null when it came from an
     * import, a bank sync or a recurrence.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<ImportBatch, $this>
     */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    /**
     * @return BelongsTo<CreditCardInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CreditCardInvoice::class, 'invoice_id');
    }

    /**
     * @return BelongsTo<RecurringTransaction, $this>
     */
    public function recurring(): BelongsTo
    {
        return $this->belongsTo(RecurringTransaction::class, 'recurring_id');
    }

    public function isInstallment(): bool
    {
        return $this->installment_group !== null;
    }

    /** The credit written when an instalment purchase was refunded. */
    public function isRefundCredit(): bool
    {
        return $this->refund_of !== null;
    }

    public function isTransfer(): bool
    {
        return $this->type === TransactionType::Transfer;
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount' => AsMoney::class,
            'occurred_on' => 'date',
            'paid' => 'boolean',
            'invoice_payment' => 'boolean',
            'installment_number' => 'integer',
            'installment_count' => 'integer',
        ];
    }
}
