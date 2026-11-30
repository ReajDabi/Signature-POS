<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Services\HqDashboardService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, HqDashboardService $dashboardService): View
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        return view('hq.dashboard', [
            'dashboard' => $dashboardService->getDashboardData(),
        ]);
    }
}
