<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\TransactionStatus;
use App\Exceptions\InsufficientCashException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidDiscountException;
use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Commission;
use App\Models\Discount;
use App\Models\InventoryLog;
use App\Models\Service;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Support\Money;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PosCheckoutService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *     idempotency_key: string,
     *     discount_id?: int|string|null,
     *     cash_tendered: int|float|string,
     *     items: array<int, array{service_id: int|string, technician_id: int|string, qty: int|string}>
     * }  $payload
     * @return array{transaction: Transaction, cash_tendered: string, change_due: string, replayed: bool}
     */
    public function checkout(User $cashier, array $payload): array
    {
        $branchId = $this->tenant->branchId();

        if ($branchId === null || (int) $cashier->branch_id !== $branchId) {
            throw new TenantViolationException('Cashier must belong to the active branch.');
        }

        $idempotencyKey = trim((string) $payload['idempotency_key']);
        $cashTendered = Money::round((string) $payload['cash_tendered']);

        return DB::transaction(function () use ($cashier, $branchId, $idempotencyKey, $cashTendered, $payload): array {
            $existing = Transaction::with(['items.service', 'items.technician', 'appliedDiscount', 'cashier'])
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $changeDue = Money::compare($cashTendered, (string) $existing->total) >= 0
                    ? Money::sub($cashTendered, (string) $existing->total)
                    : '0.00';

                return [
                    'transaction' => $existing,
                    'cash_tendered' => Money::compare($cashTendered, (string) $existing->total) >= 0
                        ? $cashTendered
                        : (string) $existing->total,
                    'change_due' => $changeDue,
                    'replayed' => true,
                ];
            }

            $branch = Branch::findOrFail($branchId);
            $now = CarbonImmutable::now('Asia/Manila');

            $resolvedLines = [];
            $subtotal = '0.00';
            /** @var array<int, array{name: string, unit: string, required: string}> $requiredStock */
            $requiredStock = [];

            foreach ($payload['items'] as $rawLine) {
                $serviceId = (int) $rawLine['service_id'];
                $technicianId = (int) $rawLine['technician_id'];
                $qty = (int) $rawLine['qty'];

                $service = Service::with('products')
                    ->where('is_active', true)
                    ->find($serviceId);

                if ($service === null) {
                    throw new TenantViolationException('One or more selected services are unavailable in this branch.');
                }

                $technician = Technician::where('is_active', true)->find($technicianId);

                if ($technician === null) {
                    throw new TenantViolationException('Selected technician is inactive or does not belong to this branch.');
                }

                $unitPrice = Money::round((string) $service->price);
                $lineTotal = Money::mul($unitPrice, (string) $qty);
                $subtotal = Money::add($subtotal, $lineTotal);

                $lineConsumables = [];
                foreach ($service->products as $product) {
                    $consumed = Money::mul((string) $product->pivot->qty_consumed, (string) $qty);
                    if (Money::compare($consumed, '0.00') <= 0) {
                        continue;
                    }

                    $lineConsumables[] = [
                        'product_id' => (int) $product->id,
                        'qty' => $consumed,
                    ];

                    if (! isset($requiredStock[$product->id])) {
                        $requiredStock[$product->id] = [
                            'name' => $product->name,
                            'unit' => $product->unit,
                            'required' => '0.00',
                        ];
                    }

                    $requiredStock[$product->id]['required'] = Money::add(
                        $requiredStock[$product->id]['required'],
                        $consumed,
                    );
                }

                $resolvedLines[] = [
                    'service' => $service,
                    'technician' => $technician,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'consumables' => $lineConsumables,
                ];
            }

            // Lock all consumed branch inventory rows in deterministic product_id order.
            $lockedInventories = collect();
            if ($requiredStock !== []) {
                $productIds = array_keys($requiredStock);
                sort($productIds);

                $lockedInventories = BranchInventory::whereIn('product_id', $productIds)
                    ->orderBy('product_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('product_id');

                foreach ($productIds as $productId) {
                    $need = $requiredStock[$productId];
                    /** @var BranchInventory|null $inventory */
                    $inventory = $lockedInventories->get($productId);
                    $available = $inventory !== null ? (string) $inventory->qty_on_hand : '0.00';

                    if (Money::compare($available, $need['required']) < 0) {
                        throw new InsufficientStockException(
                            "Insufficient stock for {$need['name']} ({$available} {$need['unit']} available, {$need['required']} {$need['unit']} required)."
                        );
                    }
                }
            }

            // Resolve active global/branch discount or promo within date window.
            $discountModel = null;
            $discountAmount = '0.00';
            $discountId = isset($payload['discount_id']) && $payload['discount_id'] !== null
                ? (int) $payload['discount_id']
                : null;

            if ($discountId !== null) {
                $discountModel = Discount::activeOn($now)->find($discountId);

                if ($discountModel === null) {
                    throw new InvalidDiscountException;
                }

                $discountAmount = $discountModel->type === DiscountType::Percent
                    ? Money::percent($subtotal, (string) $discountModel->value)
                    : (Money::compare((string) $discountModel->value, $subtotal) > 0
                        ? $subtotal
                        : Money::round((string) $discountModel->value));
            }

            $total = Money::sub($subtotal, $discountAmount);

            if (Money::compare($cashTendered, $total) < 0) {
                throw new InsufficientCashException(
                    "Cash tendered (₱{$cashTendered}) is less than the total due (₱{$total})."
                );
            }

            $changeDue = Money::sub($cashTendered, $total);

            $transaction = Transaction::create([
                'branch_id' => $branchId,
                'cashier_id' => $cashier->id,
                'discount_id' => $discountModel?->id,
                'reference' => $this->generateReference($branch),
                'idempotency_key' => $idempotencyKey,
                'subtotal' => $subtotal,
                'discount' => $discountAmount,
                'total' => $total,
                'payment_method' => 'cash',
                'status' => TransactionStatus::Completed,
            ]);

            // Allocate discount across lines proportionally so sum(line_after_discount) === total.
            $remainingDiscount = $discountAmount;
            $lineCount = count($resolvedLines);

            foreach ($resolvedLines as $index => $line) {
                $isLast = $index === $lineCount - 1;

                if (Money::compare($discountAmount, '0.00') === 0 || Money::compare($subtotal, '0.00') === 0) {
                    $lineDiscount = '0.00';
                } elseif ($isLast) {
                    $lineDiscount = $remainingDiscount;
                } else {
                    $rawShare = bcdiv(bcmul($discountAmount, $line['line_total'], 6), $subtotal, 4);
                    $lineDiscount = Money::round($rawShare);
                    if (Money::compare($lineDiscount, $remainingDiscount) > 0) {
                        $lineDiscount = $remainingDiscount;
                    }
                    $remainingDiscount = Money::sub($remainingDiscount, $lineDiscount);
                }

                $lineAfterDiscount = Money::sub($line['line_total'], $lineDiscount);

                /** @var TransactionItem $item */
                $item = TransactionItem::create([
                    'transaction_id' => $transaction->id,
                    'branch_id' => $branchId,
                    'service_id' => $line['service']->id,
                    'technician_id' => $line['technician']->id,
                    'qty' => $line['qty'],
                    'unit_price' => $line['unit_price'],
                    'line_total' => $line['line_total'],
                ]);

                $commissionRate = Money::round((string) $line['technician']->commission_rate);
                $commissionAmount = Money::percent($lineAfterDiscount, $commissionRate);

                Commission::create([
                    'branch_id' => $branchId,
                    'transaction_item_id' => $item->id,
                    'technician_id' => $line['technician']->id,
                    'rate' => $commissionRate,
                    'amount' => $commissionAmount,
                    'is_paid' => false,
                ]);

                foreach ($line['consumables'] as $consumable) {
                    /** @var BranchInventory $inventory */
                    $inventory = $lockedInventories->get($consumable['product_id']);
                    $newQty = Money::sub((string) $inventory->qty_on_hand, $consumable['qty']);
                    $inventory->update(['qty_on_hand' => $newQty]);

                    InventoryLog::create([
                        'branch_id' => $branchId,
                        'product_id' => $consumable['product_id'],
                        'transaction_item_id' => $item->id,
                        'user_id' => $cashier->id,
                        'change_qty' => '-'.$consumable['qty'],
                        'reason' => 'sale',
                    ]);
                }
            }

            $this->audit->record('transaction.completed', $transaction, null, [
                'reference' => $transaction->reference,
                'subtotal' => $subtotal,
                'discount' => $discountAmount,
                'total' => $total,
                'status' => TransactionStatus::Completed->value,
            ]);

            $transaction->load(['items.service', 'items.technician', 'appliedDiscount', 'cashier']);

            return [
                'transaction' => $transaction,
                'cash_tendered' => $cashTendered,
                'change_due' => $changeDue,
                'replayed' => false,
            ];
        });
    }

    private function generateReference(Branch $branch): string
    {
        $prefix = 'TX-'.strtoupper($branch->code).'-';
        $nextNumber = Transaction::where('branch_id', $branch->id)->count() + 1;
        $candidate = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);

        while (Transaction::where('reference', $candidate)->exists()) {
            $nextNumber++;
            $candidate = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
        }

        if (strlen($candidate) > 20) {
            $candidate = substr($prefix.strtoupper(Str::random(6)), 0, 20);
        }

        return $candidate;
    }
}
