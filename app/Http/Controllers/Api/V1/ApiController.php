<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    protected const DEFAULT_PER_PAGE = 50;

    protected const MAX_PER_PAGE = 200;

    protected function perPage(Request $request): int
    {
        return max(1, min(self::MAX_PER_PAGE, $request->integer('per_page', self::DEFAULT_PER_PAGE)));
    }

    /**
     * The validated "YYYY-MM" month, or the current one.
     */
    protected function month(?string $value): CarbonImmutable
    {
        return ($value !== null ? CarbonImmutable::createFromFormat('!Y-m', $value) : null) ?: CarbonImmutable::today()->startOfMonth();
    }

    protected function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
