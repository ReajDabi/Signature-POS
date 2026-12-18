<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\UpdateBranchInventoryRequest;
use App\Models\BranchInventory;
use App\Models\InventoryLog;
use App\Services\InventoryAdjustmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null, 403);

        $branch = $user->branch;
        $branchLabel = $branch !== null
            ? "{$branch->name} · {$branch->code}"
            : 'Branch Scope';

        $inventories = BranchInventory::query()
            ->where('branch_id', $user->branch_id)
            ->with(['product' => static fn ($query) => $query->withCount('services')])
            ->get()
            ->sortBy(static fn (BranchInventory $inv): string => mb_strtolower($inv->product?->name ?? ''))
            ->values();

        $initialInventory = $inventories->map(static fn (BranchInventory $inv): array => [
            'id' => $inv->id,
            'product' => $inv->product?->name ?? 'Unknown Product',
            'unit' => $inv->product?->unit ?? 'pcs',
            'qty_on_hand' => number_format((float) $inv->qty_on_hand, 2, '.', ''),
            'low_stock_threshold' => number_format((float) $inv->low_stock_threshold, 2, '.', ''),
            'used_in' => (int) ($inv->product?->services_count ?? 0),
        ])->all();

        $initialLogs = InventoryLog::query()
            ->where('branch_id', $user->branch_id)
            ->with(['product', 'user'])
            ->latest('created_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(static function (InventoryLog $log): array {
                $delta = (float) $log->change_qty;
                $formatted = number_format($delta, 2, '.', '');

                return [
                    'id' => $log->id,
                    'time' => $log->created_at?->timezone('Asia/Manila')->format('M d, h:i A') ?? '—',
                    'product' => $log->product?->name ?? 'Unknown Product',
                    'change' => $delta > 0 ? '+'.$formatted : $formatted,
                    'unit' => $log->product?->unit ?? 'pcs',
                    'reason' => $log->reason,
                    'user' => $log->user?->name ?? 'System',
                ];
            })
            ->all();

        return view('manager.inventory.index', [
            'branchLabel' => $branchLabel,
            'initialInventory' => $initialInventory,
            'initialLogs' => $initialLogs,
        ]);
    }

    public function update(
        UpdateBranchInventoryRequest $request,
        BranchInventory $inventory,
        InventoryAdjustmentService $adjustmentService,
    ): RedirectResponse {
        $updated = $adjustmentService->adjust($inventory, $request->validated(), $request->user());
        $productName = $updated->product?->name ?? 'Item';

        return redirect()
            ->route('manager.inventory.index')
            ->with('status', "Updated {$productName} stock.");
    }
}
