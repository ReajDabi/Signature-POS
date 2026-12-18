<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Enums\TransactionStatus;
use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ShiftTransactionController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $cashier */
        $cashier = $request->user();
        $cashier->loadMissing('branch');

        $branchLabel = $cashier->branch
            ? "{$cashier->branch->name} · {$cashier->branch->code}"
            : 'Branch POS';

        $startOfDay = CarbonImmutable::now('Asia/Manila')->startOfDay()->utc();
        $endOfDay = CarbonImmutable::now('Asia/Manila')->endOfDay()->utc();

        $dbTransactions = Transaction::with(['items.service', 'items.technician', 'appliedDiscount', 'cashier'])
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->latest('id')
            ->get();

        $formatMoney = static fn (string $amount): string => '₱ '.number_format((float) $amount, 2);

        $cashCollected = '0.00';
        $discountsApplied = '0.00';
        $completedCount = 0;
        $voidedRefs = [];

        $shiftTransactions = $dbTransactions->map(function (Transaction $tx) use (
            &$cashCollected,
            &$discountsApplied,
            &$completedCount,
            &$voidedRefs,
            $formatMoney
        ): array {
            if ($tx->status === TransactionStatus::Completed) {
                $completedCount++;
                $cashCollected = Money::add($cashCollected, (string) $tx->total);
                $discountsApplied = Money::add($discountsApplied, (string) $tx->discount);
            } elseif ($tx->status === TransactionStatus::Voided) {
                $voidedRefs[] = $tx->reference;
            }

            $hasDiscount = Money::compare((string) $tx->discount, '0.00') > 0;
            $discountLabel = $tx->appliedDiscount?->label ? " ({$tx->appliedDiscount->label})" : '';

            return [
                'id' => $tx->id,
                'ref' => $tx->reference,
                'time' => $tx->created_at?->timezone('Asia/Manila')->format('h:i A') ?? '',
                'services' => $tx->items->map(fn ($i) => $i->service?->name ?? 'Service')->unique()->implode(', '),
                'technicians' => $tx->items->map(fn ($i) => $i->technician?->name ?? 'Unassigned')->unique()->implode(', '),
                'subtotal' => $formatMoney((string) $tx->subtotal),
                'discount' => $hasDiscount ? '-'.$formatMoney((string) $tx->discount).$discountLabel : '—',
                'total' => $formatMoney((string) $tx->total),
                'tendered' => $formatMoney((string) $tx->total),
                'change' => '₱ 0.00',
                'status' => $tx->status->value,
                'items' => $tx->items->map(fn ($i): array => [
                    'name' => $i->service?->name ?? 'Service',
                    'qty' => $i->qty,
                    'tech' => $i->technician?->name ?? 'Unassigned',
                    'line' => $formatMoney((string) $i->line_total),
                ])->values()->all(),
            ];
        })->values()->all();

        $kpis = [
            'cash_collected' => $formatMoney($cashCollected),
            'completed_hint' => $completedCount.' completed ticket'.($completedCount === 1 ? '' : 's'),
            'discounts_applied' => $formatMoney($discountsApplied),
            'discount_hint' => 'Today\'s shift discounts',
            'voided_count' => (string) count($voidedRefs),
            'voided_hint' => $voidedRefs !== [] ? implode(', ', $voidedRefs) : 'None today',
        ];

        return view('cashier.transactions.index', [
            'branchLabel' => $branchLabel,
            'cashierName' => $cashier->name,
            'shiftTransactions' => $shiftTransactions,
            'kpis' => $kpis,
        ]);
    }
}
