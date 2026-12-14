<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\BranchInventory;
use App\Models\InventoryLog;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class InventoryAdjustmentService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{mode: string, qty: string|int|float, low_stock_threshold: string|int|float}  $data
     */
    public function adjust(BranchInventory $inventory, array $data, User $actor): BranchInventory
    {
        return DB::transaction(function () use ($inventory, $data, $actor): BranchInventory {
            /** @var BranchInventory $locked */
            $locked = BranchInventory::query()
                ->where('branch_id', $actor->branch_id)
                ->lockForUpdate()
                ->findOrFail($inventory->id);

            $beforeQty = Money::round((string) $locked->qty_on_hand);
            $beforeThreshold = Money::round((string) $locked->low_stock_threshold);
            $before = [
                'qty_on_hand' => $beforeQty,
                'low_stock_threshold' => $beforeThreshold,
            ];

            $mode = $data['mode'];
            $delta = Money::round((string) $data['qty']);
            $newThreshold = Money::round((string) $data['low_stock_threshold']);

            if ($mode === 'restock') {
                $newQty = Money::add($beforeQty, $delta);
                $signedDelta = $delta;
                $reason = 'restock';
                $auditAction = 'inventory.restocked';
            } else {
                if (Money::compare($delta, $beforeQty) > 0) {
                    throw new InsufficientStockException('Deduction quantity exceeds available stock.');
                }

                $newQty = Money::sub($beforeQty, $delta);
                $signedDelta = Money::compare($delta, '0.00') > 0 ? '-'.$delta : '0.00';
                $reason = 'adjustment';
                $auditAction = Money::compare($delta, '0.00') > 0 ? 'inventory.deducted' : 'inventory.adjusted';
            }

            $locked->qty_on_hand = $newQty;
            $locked->low_stock_threshold = $newThreshold;
            $locked->save();

            if (Money::compare($delta, '0.00') > 0) {
                InventoryLog::create([
                    'branch_id' => $locked->branch_id,
                    'product_id' => $locked->product_id,
                    'transaction_item_id' => null,
                    'user_id' => $actor->id,
                    'change_qty' => $signedDelta,
                    'reason' => $reason,
                ]);
            }

            $after = [
                'qty_on_hand' => Money::round((string) $locked->qty_on_hand),
                'low_stock_threshold' => Money::round((string) $locked->low_stock_threshold),
            ];

            if ($before !== $after) {
                $this->audit->record($auditAction, $locked, $before, $after);
            }

            return $locked->fresh('product');
        });
    }
}
