<?php

namespace App\Http\Controllers;

use App\Finance\Dashboard\DashboardReport;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardReport $report): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return view('dashboard.index', [
            'user' => $user,
            'month' => Carbon::today()->locale('pt_BR')->translatedFormat('F \d\e Y'),
            'overview' => $report->for($user),
        ]);
    }
}
