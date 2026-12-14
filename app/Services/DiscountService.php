<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Models\Discount;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class DiscountService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{label: string, kind: string, type: string, value: string, scope: string, branch_id: int|string|null, starts_at?: string|null, ends_at?: string|null, is_active: bool}  $data
     */
    public function create(array $data): Discount
    {
        return DB::transaction(function () use ($data): Discount {
            $branchId = $data['scope'] === 'branch' ? (int) $data['branch_id'] : null;

            $discount = Discount::create([
                'branch_id' => $branchId,
                'label' => $data['label'],
                'kind' => DiscountKind::from($data['kind']),
                'type' => DiscountType::from($data['type']),
                'value' => Money::round((string) $data['value']),
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'is_active' => $data['is_active'],
            ]);

            $this->audit->record(
                'discount.created',
                $discount,
                null,
                $this->snapshot($discount),
            );

            return $discount->fresh('branch');
        });
    }

    /**
     * @param  array{label: string, kind: string, type: string, value: string, scope: string, branch_id: int|string|null, starts_at?: string|null, ends_at?: string|null, is_active: bool}  $data
     */
    public function update(Discount $discount, array $data): Discount
    {
        return DB::transaction(function () use ($discount, $data): Discount {
            $before = $this->snapshot($discount);
            $branchId = $data['scope'] === 'branch' ? (int) $data['branch_id'] : null;

            if ($discount->branch_id !== $branchId) {
                $discount->forceFill(['branch_id' => $branchId]);
                $discount->saveQuietly();
            }

            $discount->fill([
                'label' => $data['label'],
                'kind' => DiscountKind::from($data['kind']),
                'type' => DiscountType::from($data['type']),
                'value' => Money::round((string) $data['value']),
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'is_active' => $data['is_active'],
            ]);
            $discount->save();

            $after = $this->snapshot($discount);

            if ($before !== $after) {
                $this->audit->record('discount.updated', $discount, $before, $after);
            }

            return $discount->fresh('branch');
        });
    }

    public function toggleActive(Discount $discount): Discount
    {
        return $this->update($discount, [
            'label' => $discount->label,
            'kind' => $discount->kind->value,
            'type' => $discount->type->value,
            'value' => Money::round((string) $discount->value),
            'scope' => $discount->branch_id === null ? 'global' : 'branch',
            'branch_id' => $discount->branch_id,
            'starts_at' => $discount->starts_at?->toDateString(),
            'ends_at' => $discount->ends_at?->toDateString(),
            'is_active' => ! $discount->is_active,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Discount $discount): array
    {
        return [
            'label' => $discount->label,
            'kind' => $discount->kind->value,
            'type' => $discount->type->value,
            'value' => Money::round((string) $discount->value),
            'branch_id' => $discount->branch_id,
            'starts_at' => $discount->starts_at?->toDateString(),
            'ends_at' => $discount->ends_at?->toDateString(),
            'is_active' => (bool) $discount->is_active,
        ];
    }
}
