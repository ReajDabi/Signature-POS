<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Models\BranchInventory;
use App\Models\Commission;
use App\Models\InventoryLog;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TransactionVoidService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function void(Transaction $transaction, User $manager, string $reason): Transaction
    {
        return DB::transaction(function () use ($transaction, $manager, $reason): Transaction {
            /** @var Transaction $locked */
            $locked = Transaction::query()
                ->with(['items.commission'])
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === TransactionStatus::Voided) {
                throw ValidationException::withMessages([
                    'void_reason' => 'This transaction has already been voided.',
                ]);
            }

            $branchId = (int) $locked->branch_id;
            $itemIds = $locked->items->pluck('id')->all();

            // Block void if any technician commission on this ticket has already been paid out.
            $hasPaidCommission = $itemIds !== [] && Commission::query()
                ->where('branch_id', $branchId)
                ->whereIn('transaction_item_id', $itemIds)
                ->where('is_paid', true)
                ->exists();

            if ($hasPaidCommission) {
                throw ValidationException::withMessages([
                    'void_reason' => 'Cannot void a transaction with already-paid technician commissions.',
                ]);
            }

            // Reverse unpaid commissions tied to this transaction's line items.
            if ($itemIds !== []) {
                Commission::query()
                    ->where('branch_id', $branchId)
                    ->whereIn('transaction_item_id', $itemIds)
                    ->where('is_paid', false)
                    ->delete();
            }

            // Restore exact consumed stock recorded at checkout in deterministic product_id order.
            if ($itemIds !== []) {
                $saleLogs = InventoryLog::query()
                    ->where('branch_id', $branchId)
                    ->whereIn('transaction_item_id', $itemIds)
                    ->where('reason', 'sale')
                    ->get(['product_id', 'transaction_item_id', 'change_qty']);

                /** @var array<int, string> $restoreByProduct */
                $restoreByProduct = [];
                /** @var array<int, int> $sampleItemByProduct */
                $sampleItemByProduct = [];

                foreach ($saleLogs as $log) {
                    $productId = (int) $log->product_id;
                    $restoredQty = Money::round(ltrim((string) $log->change_qty, '-'));
                    if (Money::compare($restoredQty, '0.00') <= 0) {
                        continue;
                    }

                    $restoreByProduct[$productId] = Money::add($restoreByProduct[$productId] ?? '0.00', $restoredQty);
                    $sampleItemByProduct[$productId] = (int) $log->transaction_item_id;
                }

                if ($restoreByProduct !== []) {
                    $productIds = array_keys($restoreByProduct);
                    sort($productIds);

                    $inventories = BranchInventory::query()
                        ->where('branch_id', $branchId)
                        ->whereIn('product_id', $productIds)
                        ->orderBy('product_id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('product_id');

                    foreach ($productIds as $productId) {
                        $restoreQty = $restoreByProduct[$productId];
                        /** @var BranchInventory|null $inventory */
                        $inventory = $inventories->get($productId);

                        if ($inventory !== null) {
                            $inventory->update([
                                'qty_on_hand' => Money::add((string) $inventory->qty_on_hand, $restoreQty),
                            ]);
                        } else {
                            BranchInventory::create([
                                'branch_id' => $branchId,
                                'product_id' => $productId,
                                'qty_on_hand' => $restoreQty,
                                'low_stock_threshold' => '0.00',
                            ]);
                        }

                        InventoryLog::create([
                            'branch_id' => $branchId,
                            'product_id' => $productId,
                            'transaction_item_id' => $sampleItemByProduct[$productId],
                            'user_id' => $manager->id,
                            'change_qty' => $restoreQty,
                            'reason' => 'void',
                        ]);
                    }
                }
            }

            $voidedAt = CarbonImmutable::now('Asia/Manila');

            $locked->forceFill([
                'status' => TransactionStatus::Voided,
                'void_reason' => $reason,
                'voided_at' => $voidedAt,
                'voided_by' => $manager->id,
            ])->save();

            $this->audit->record(
                'transaction.voided',
                $locked,
                ['status' => TransactionStatus::Completed->value],
                [
                    'reference' => $locked->reference,
                    'status' => TransactionStatus::Voided->value,
                    'reason' => $reason,
                ],
                $branchId,
            );

            return $locked->fresh(['cashier', 'appliedDiscount', 'items.service', 'items.technician']);
        });
    }
}
