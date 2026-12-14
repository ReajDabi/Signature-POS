<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\PayBulkCommissionsRequest;
use App\Http\Requests\Manager\StoreTechnicianRequest;
use App\Http\Requests\Manager\UpdateTechnicianRequest;
use App\Models\Commission;
use App\Models\Service;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Services\TechnicianCommissionService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TechnicianController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null, 403);

        $branch = $user->branch;
        $branchLabel = $branch !== null ? "{$branch->name} · {$branch->code}" : 'Branch Scope';

        $technicians = Technician::query()
            ->withCount('transactionItems')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $commissionRelations = ['technician:id,name', 'transactionItem'];
        if (method_exists(TransactionItem::class, 'transaction')) {
            $commissionRelations[] = 'transactionItem.transaction:id,reference';
        }
        if (method_exists(TransactionItem::class, 'service')) {
            $commissionRelations[] = 'transactionItem.service:id,name';
        }

        $commissions = Commission::query()
            ->with($commissionRelations)
            ->orderBy('is_paid')
            ->orderByDesc('id')
            ->get();

        if ($technicians->isEmpty() && $commissions->isEmpty()) {
            return view('manager.technicians.index', [
                'branchLabel' => $branchLabel,
                'initialTechs' => $this->fallbackTechs(),
                'initialCommissions' => $this->fallbackCommissions(),
            ]);
        }

        $initialTechs = $technicians->map(static fn (Technician $tech): array => [
            'id' => $tech->id,
            'name' => $tech->name,
            'commission_rate' => Money::round((string) $tech->commission_rate),
            'completed_items' => (int) $tech->transaction_items_count,
            'is_active' => (bool) $tech->is_active,
        ])->values()->all();

        $initialCommissions = $commissions->map(fn (Commission $row): array => $this->mapCommission($row))->values()->all();

        return view('manager.technicians.index', [
            'branchLabel' => $branchLabel,
            'initialTechs' => $initialTechs,
            'initialCommissions' => $initialCommissions,
        ]);
    }

    public function store(StoreTechnicianRequest $request, TechnicianCommissionService $service): RedirectResponse
    {
        $technician = $service->createTechnician((int) $request->user()->branch_id, $request->validated());

        return redirect()->route('manager.technicians.index')->with('status', "{$technician->name} added to branch team.");
    }

    public function update(UpdateTechnicianRequest $request, Technician $technician, TechnicianCommissionService $service): RedirectResponse
    {
        $updated = $service->updateTechnician($technician, $request->validated());

        return redirect()->route('manager.technicians.index')->with('status', "{$updated->name} updated.");
    }

    public function toggle(Request $request, Technician $technician, TechnicianCommissionService $service): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null || (int) $technician->branch_id !== (int) $user->branch_id, 403);

        $updated = $service->toggleTechnician($technician);
        $state = $updated->is_active ? 'activated' : 'deactivated';

        return redirect()->route('manager.technicians.index')->with('status', "{$updated->name} {$state}.");
    }

    public function markPaid(Request $request, Commission $commission, TechnicianCommissionService $service): RedirectResponse
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null || (int) $commission->branch_id !== (int) $user->branch_id, 403);

        $settled = $service->markCommissionPaid($commission);
        $amount = number_format((float) Money::round((string) $settled->amount), 2);
        $techName = $settled->technician?->name ?? 'Technician';

        return redirect()->route('manager.technicians.index')->with('status', "Marked ₱ {$amount} paid to {$techName}.");
    }

    public function markBulkPaid(PayBulkCommissionsRequest $request, TechnicianCommissionService $service): RedirectResponse
    {
        $count = $service->markManyPaid((int) $request->user()->branch_id, $request->validated('commission_ids'));
        $message = $count > 0 ? "Marked {$count} commission entries as paid." : 'No unpaid commissions were selected.';

        return redirect()->route('manager.technicians.index')->with('status', $message);
    }

    /** @return array<string, mixed> */
    private function mapCommission(Commission $row): array
    {
        $item = $row->transactionItem;
        $txRef = 'TX-#'.$row->transaction_item_id;
        $serviceName = 'Service';

        if ($item !== null) {
            if ($item->relationLoaded('transaction') && $item->transaction !== null) {
                $txRef = $item->transaction->reference;
            } elseif ($item->transaction_id !== null) {
                $txRef = Transaction::query()->whereKey($item->transaction_id)->value('reference') ?? $txRef;
            }

            if ($item->relationLoaded('service') && $item->service !== null) {
                $serviceName = $item->service->name;
            } elseif ($item->service_id !== null) {
                $serviceName = Service::withoutGlobalScopes()->whereKey($item->service_id)->value('name') ?? $serviceName;
            }
        }

        return [
            'id' => $row->id,
            'tx_ref' => $txRef,
            'service' => $serviceName,
            'technician' => $row->technician?->name ?? 'Unknown',
            'rate' => Money::round((string) $row->rate),
            'amount' => Money::round((string) $row->amount),
            'is_paid' => (bool) $row->is_paid,
            'paid_at' => $row->paid_at !== null
                ? CarbonImmutable::instance($row->paid_at)->setTimezone('Asia/Manila')->format('Y-m-d H:i')
                : null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fallbackTechs(): array
    {
        return [
            ['id' => 1, 'name' => 'Maria Santos', 'commission_rate' => '15.00', 'completed_items' => 24, 'is_active' => true],
            ['id' => 2, 'name' => 'Jun Reyes', 'commission_rate' => '12.00', 'completed_items' => 19, 'is_active' => true],
            ['id' => 3, 'name' => 'Ana Dela Cruz', 'commission_rate' => '10.00', 'completed_items' => 16, 'is_active' => true],
            ['id' => 4, 'name' => 'Liza Mendoza', 'commission_rate' => '10.00', 'completed_items' => 12, 'is_active' => true],
            ['id' => 5, 'name' => 'Grace Navarro', 'commission_rate' => '10.00', 'completed_items' => 4, 'is_active' => false],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fallbackCommissions(): array
    {
        return [
            ['id' => 224, 'tx_ref' => 'TX-TCC-041', 'service' => 'Rebond', 'technician' => 'Maria Santos', 'rate' => '15.00', 'amount' => '375.00', 'is_paid' => false, 'paid_at' => null],
            ['id' => 223, 'tx_ref' => 'TX-TCC-041', 'service' => 'Haircut (Women)', 'technician' => 'Jun Reyes', 'rate' => '12.00', 'amount' => '42.00', 'is_paid' => false, 'paid_at' => null],
            ['id' => 219, 'tx_ref' => 'TX-TCC-037', 'service' => 'Pedicure', 'technician' => 'Ana Dela Cruz', 'rate' => '10.00', 'amount' => '30.00', 'is_paid' => true, 'paid_at' => '2026-11-25 18:00'],
        ];
    }
}
