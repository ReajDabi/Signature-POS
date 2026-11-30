<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\StoreBranchStaffRequest;
use App\Http\Requests\Manager\UpdateBranchStaffRequest;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StaffController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', User::class);

        $actor = $request->user();

        $staff = User::query()
            ->with(['branch:id,code,name', 'roles:id,name'])
            ->orderBy('name')
            ->get();

        return view('manager.staff.index', [
            'staff' => $staff,
            'branch' => $actor?->branch,
            'currentUserId' => $actor?->id,
            'cashierRole' => UserRole::BranchCashier->value,
        ]);
    }

    public function store(StoreBranchStaffRequest $request, UserService $userService): RedirectResponse
    {
        $created = $userService->create($request->validated());

        return redirect()
            ->route('manager.staff.index')
            ->with('status', "{$created->name} added as Branch Cashier.");
    }

    public function update(UpdateBranchStaffRequest $request, User $staff, UserService $userService): RedirectResponse
    {
        $updated = $userService->update($staff, $request->validated());

        return redirect()
            ->route('manager.staff.index')
            ->with('status', "{$updated->name} updated.");
    }
}
