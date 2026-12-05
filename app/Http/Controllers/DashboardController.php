<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('dashboard.index', [
            'user' => $request->user(),
            'month' => Carbon::today()->locale('pt_BR')->translatedFormat('F \d\e Y'),
        ]);
    }
}
