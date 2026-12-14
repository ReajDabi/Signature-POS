<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Commission;
use App\Models\Technician;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TechnicianCommissionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array{name: string, commission_rate: string, is_active: bool} $data */
    public function createTechnician(int $branchId, array $data): Technician
    {
        return DB::transaction(function () use ($branchId, $data): Technician {
            $technician = Technician::create([
                'branch_id' => $branchId,
                'name' => $data['name'],
                'commission_rate' => Money::round((string) $data['commission_rate']),
                'is_active' => $data['is_active'],
            ]);

            $this->audit->record('technician.created', $technician, null, $this->technicianSnapshot($technician), $branchId);

            return $technician->fresh();
        });
    }

    /** @param array{name: string, commission_rate: string, is_active: bool} $data */
    public function updateTechnician(Technician $technician, array $data): Technician
    {
        return DB::transaction(function () use ($technician, $data): Technician {
            $before = $this->technicianSnapshot($technician);

            $technician->fill([
                'name' => $data['name'],
                'commission_rate' => Money::round((string) $data['commission_rate']),
                'is_active' => $data['is_active'],
            ]);
            $technician->save();

            $after = $this->technicianSnapshot($technician);

            if ($before !== $after) {
                $this->audit->record('technician.updated', $technician, $before, $after, (int) $technician->branch_id);
            }

            return $technician->fresh();
        });
    }

    public function toggleTechnician(Technician $technician): Technician
    {
        return $this->updateTechnician($technician, [
            'name' => $technician->name,
            'commission_rate' => Money::round((string) $technician->commission_rate),
            'is_active' => ! $technician->is_active,
        ]);
    }

    public function markCommissionPaid(Commission $commission): Commission
    {
        return DB::transaction(function () use ($commission): Commission {
            $locked = Commission::query()->whereKey($commission->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_paid) {
                return $locked->fresh('technician');
            }

            $paidAt = CarbonImmutable::now('Asia/Manila');

            $locked->forceFill([
                'is_paid' => true,
                'paid_at' => $paidAt,
            ])->save();

            $this->audit->record(
                'commission.marked_paid',
                $locked,
                ['is_paid' => false, 'paid_at' => null],
                [
                    'is_paid' => true,
                    'paid_at' => $paidAt->format('Y-m-d H:i'),
                    'amount' => Money::round((string) $locked->amount),
                ],
                (int) $locked->branch_id,
            );

            return $locked->fresh('technician');
        });
    }

    /** @param array<int, int|string> $commissionIds */
    public function markManyPaid(int $branchId, array $commissionIds): int
    {
        return DB::transaction(function () use ($branchId, $commissionIds): int {
            $ids = array_values(array_unique(array_map('intval', $commissionIds)));

            $unpaidRows = Commission::query()
                ->where('branch_id', $branchId)
                ->whereIn('id', $ids)
                ->where('is_paid', false)
                ->lockForUpdate()
                ->get();

            if ($unpaidRows->isEmpty()) {
                return 0;
            }

            $paidAt = CarbonImmutable::now('Asia/Manila');

            foreach ($unpaidRows as $row) {
                $row->forceFill([
                    'is_paid' => true,
                    'paid_at' => $paidAt,
                ])->save();

                $this->audit->record(
                    'commission.marked_paid',
                    $row,
                    ['is_paid' => false, 'paid_at' => null],
                    [
                        'is_paid' => true,
                        'paid_at' => $paidAt->format('Y-m-d H:i'),
                        'amount' => Money::round((string) $row->amount),
                    ],
                    $branchId,
                );
            }

            return $unpaidRows->count();
        });
    }

    /** @return array<string, mixed> */
    private function technicianSnapshot(Technician $technician): array
    {
        return [
            'name' => $technician->name,
            'commission_rate' => Money::round((string) $technician->commission_rate),
            'is_active' => (bool) $technician->is_active,
        ];
    }
}
