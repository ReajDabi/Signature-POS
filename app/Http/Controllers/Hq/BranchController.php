<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hq\StoreHqBranchRequest;
use App\Http\Requests\Hq\UpdateHqBranchRequest;
use App\Models\Branch;
use App\Services\BranchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BranchController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $branches = Branch::query()
            ->with([
                'users' => static fn ($q) => $q
                    ->role(UserRole::BranchManager->value)
                    ->orderByDesc('is_active')
                    ->orderBy('name'),
            ])
            ->withCount([
                'technicians' => static fn ($q) => $q->where('is_active', true),
            ])
            ->orderBy('name')
            ->get();

        $initialBranches = $branches->isNotEmpty()
            ? $branches->map(static fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
                'address' => $branch->address ?? '',
                'manager' => $branch->users->first()?->name ?? 'Unassigned',
                'technicians' => (int) $branch->technicians_count,
                'is_active' => (bool) $branch->is_active,
            ])->values()->all()
            : $this->fallbackBranches();

        return view('hq.branches.index', [
            'initialBranches' => $initialBranches,
        ]);
    }

    public function store(StoreHqBranchRequest $request, BranchService $branchService): RedirectResponse
    {
        $branch = $branchService->create($request->validated());

        return redirect()->route('hq.branches.index')->with('status', "{$branch->name} added.");
    }

    public function update(UpdateHqBranchRequest $request, Branch $branch, BranchService $branchService): RedirectResponse
    {
        $updated = $branchService->update($branch, $request->validated());

        return redirect()->route('hq.branches.index')->with('status', "{$updated->name} updated.");
    }

    public function toggle(Request $request, Branch $branch, BranchService $branchService): RedirectResponse
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $updated = $branchService->toggleActive($branch);
        $state = $updated->is_active ? 'activated' : 'deactivated';

        return redirect()->route('hq.branches.index')->with('status', "{$updated->name} ({$updated->code}) {$state}.");
    }

    /** @return array<int, array<string, mixed>> */
    private function fallbackBranches(): array
    {
        return [
            ['id' => 1, 'name' => 'Tagum City Center', 'code' => 'TCC', 'address' => 'National Highway, Tagum City', 'manager' => 'Ana Reyes', 'technicians' => 4, 'is_active' => true],
            ['id' => 2, 'name' => 'Apokon', 'code' => 'APK', 'address' => 'Apokon Road, Tagum City', 'manager' => 'Belen Cruz', 'technicians' => 4, 'is_active' => true],
            ['id' => 3, 'name' => 'Visayan Village', 'code' => 'VSV', 'address' => 'Visayan Village, Tagum City', 'manager' => 'Carmen Diaz', 'technicians' => 4, 'is_active' => true],
        ];
    }
}
