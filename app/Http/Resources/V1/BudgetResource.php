<?php

namespace App\Http\Resources\V1;

use App\Finance\BudgetLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BudgetLine $resource
 */
class BudgetResource extends JsonResource
{
    public function __construct(BudgetLine $line)
    {
        parent::__construct($line);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;

        return [
            'category' => [
                'id' => $line->budget->category->id,
                'name' => $line->budget->category->fullName(),
            ],
            'month' => $line->budget->month->format('Y-m'),
            'planned' => $line->planned()->cents,
            'spent' => $line->spent->cents,
            'remaining' => $line->remaining()->cents,
            'percent' => $line->percent(),
            'status' => $line->status(),
        ];
    }
}
