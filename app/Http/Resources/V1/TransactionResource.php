<?php

namespace App\Http\Resources\V1;

use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Signed integer cents: income positive, expense negative; each leg of a transfer is
 * its own transaction sharing a transfer_id.
 *
 * @mixin Transaction
 */
class TransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : [
                'id' => $this->category->id,
                'name' => $this->category->name,
            ]),
            'type' => $this->type->value,
            'amount' => $this->amount->cents,
            'occurred_on' => $this->occurred_on->toDateString(),
            'description' => $this->description,
            'paid' => $this->paid,
            'transfer_id' => $this->transfer_id,
            'installment' => $this->isInstallment() ? ['number' => $this->installment_number, 'count' => $this->installment_count] : null,
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator === null ? null : [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ]),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
