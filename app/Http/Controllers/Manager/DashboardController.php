<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Services\ManagerDashboardService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, ManagerDashboardService $dashboardService): View
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null, 403);

        $branch = $user->branch;
        $branchName = $branch?->name ?? 'Branch';
        $branchLabel = $branch !== null ? "{$branch->name} · {$branch->code}" : 'Branch Scope';

        return view('manager.dashboard', [
            'branchName' => $branchName,
            'branchLabel' => $branchLabel,
            'dashboard' => $dashboardService->getDashboardData(),
        ]);
    }
}
