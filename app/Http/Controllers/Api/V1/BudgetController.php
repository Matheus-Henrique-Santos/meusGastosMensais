<?php

namespace App\Http\Controllers\Api\V1;

use App\Finance\BudgetLine;
use App\Finance\BudgetReport;
use App\Http\Resources\V1\BudgetResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends ApiController
{
    /**
     * The month's budgets with planned, spent (paid expenses only) and status.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $this->month($filters['month'] ?? null);

        return response()->json([
            'month' => $month->format('Y-m'),
            'data' => BudgetReport::for($this->user($request), $month)
                ->map(fn (BudgetLine $line): array => (new BudgetResource($line))->toArray($request))
                ->all(),
        ]);
    }
}
