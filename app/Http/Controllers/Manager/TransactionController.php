<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\VoidTransactionRequest;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Services\TransactionVoidService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TransactionController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null, 403);

        $branch = $user->branch;
        $branchLabel = $branch !== null ? "{$branch->name} · {$branch->code}" : 'Branch Scope';

        $rows = Transaction::query()
            ->with([
                'cashier:id,name',
                'appliedDiscount:id,label',
                'items.service:id,name',
                'items.technician:id,name',
                'items.commission:id,transaction_item_id,amount',
            ])
            ->latest('created_at')
            ->latest('id')
            ->get();

        $initialTransactions = $rows->isEmpty()
            ? $this->fallbackTransactions()
            : $rows->map(fn (Transaction $tx): array => $this->mapTransaction($tx))->values()->all();

        return view('manager.transactions.index', [
            'branchLabel' => $branchLabel,
            'initialTransactions' => $initialTransactions,
        ]);
    }

    public function void(VoidTransactionRequest $request, Transaction $transaction, TransactionVoidService $voidService): RedirectResponse
    {
        $voided = $voidService->void($transaction, $request->user(), (string) $request->validated('void_reason'));

        return redirect()
            ->route('manager.transactions.index')
            ->with('status', "{$voided->reference} marked as voided.");
    }

    /** @return array<string, mixed> */
    private function mapTransaction(Transaction $tx): array
    {
        $createdAt = $tx->created_at !== null
            ? CarbonImmutable::instance($tx->created_at)->setTimezone('Asia/Manila')
            : CarbonImmutable::now('Asia/Manila');

        return [
            'id' => $tx->id,
            'ref' => $tx->reference,
            'timestamp' => $createdAt->format('Y-m-d H:i'),
            'date' => $createdAt->format('Y-m-d'),
            'cashier' => $tx->cashier?->name ?? 'Cashier',
            'discount_label' => $tx->appliedDiscount?->label,
            'subtotal' => Money::round((string) $tx->subtotal),
            'discount' => Money::round((string) $tx->discount),
            'total' => Money::round((string) $tx->total),
            'cash_tendered' => Money::round((string) $tx->total),
            'status' => $tx->status->value,
            'void_reason' => $tx->void_reason,
            'items' => $tx->items->map(static fn (TransactionItem $item): array => [
                'service' => $item->service?->name ?? 'Service',
                'technician' => $item->technician?->name ?? 'Unassigned',
                'qty' => (int) $item->qty,
                'unit_price' => Money::round((string) $item->unit_price),
                'line_total' => Money::round((string) $item->line_total),
                'commission' => $item->commission !== null
                    ? Money::round((string) $item->commission->amount)
                    : '0.00',
            ])->values()->all(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fallbackTransactions(): array
    {
        return [
            [
                'id' => 41,
                'ref' => 'TX-TCC-041',
                'timestamp' => '2026-11-26 11:42',
                'date' => '2026-11-26',
                'cashier' => 'Ana Reyes',
                'discount_label' => null,
                'subtotal' => '2850.00',
                'discount' => '0.00',
                'total' => '2850.00',
                'cash_tendered' => '3000.00',
                'status' => 'completed',
                'void_reason' => null,
                'items' => [
                    ['service' => 'Rebond', 'technician' => 'Maria Santos', 'qty' => 1, 'unit_price' => '2500.00', 'line_total' => '2500.00', 'commission' => '375.00'],
                    ['service' => 'Haircut (Women)', 'technician' => 'Jun Reyes', 'qty' => 1, 'unit_price' => '350.00', 'line_total' => '350.00', 'commission' => '42.00'],
                ],
            ],
            [
                'id' => 40,
                'ref' => 'TX-TCC-040',
                'timestamp' => '2026-11-26 11:15',
                'date' => '2026-11-26',
                'cashier' => 'Ana Reyes',
                'discount_label' => null,
                'subtotal' => '450.00',
                'discount' => '0.00',
                'total' => '450.00',
                'cash_tendered' => '500.00',
                'status' => 'voided',
                'void_reason' => 'Duplicate entry',
                'items' => [
                    ['service' => 'Gel Polish', 'technician' => 'Ana Dela Cruz', 'qty' => 1, 'unit_price' => '450.00', 'line_total' => '450.00', 'commission' => '45.00'],
                ],
            ],
            [
                'id' => 39,
                'ref' => 'TX-TCC-039',
                'timestamp' => '2026-11-26 10:34',
                'date' => '2026-11-26',
                'cashier' => 'Ana Reyes',
                'discount_label' => 'Senior citizen 20%',
                'subtotal' => '350.00',
                'discount' => '70.00',
                'total' => '280.00',
                'cash_tendered' => '300.00',
                'status' => 'completed',
                'void_reason' => null,
                'items' => [
                    ['service' => 'Haircut (Women)', 'technician' => 'Jun Reyes', 'qty' => 1, 'unit_price' => '350.00', 'line_total' => '350.00', 'commission' => '33.60'],
                ],
            ],
            [
                'id' => 38,
                'ref' => 'TX-TCC-038',
                'timestamp' => '2026-11-26 09:50',
                'date' => '2026-11-26',
                'cashier' => 'Ana Reyes',
                'discount_label' => 'Promo 100 off',
                'subtotal' => '1800.00',
                'discount' => '100.00',
                'total' => '1700.00',
                'cash_tendered' => '2000.00',
                'status' => 'completed',
                'void_reason' => null,
                'items' => [
                    ['service' => 'Hair Color (Full)', 'technician' => 'Maria Santos', 'qty' => 1, 'unit_price' => '1800.00', 'line_total' => '1800.00', 'commission' => '255.00'],
                ],
            ],
            [
                'id' => 37,
                'ref' => 'TX-TCC-037',
                'timestamp' => '2026-11-25 17:18',
                'date' => '2026-11-25',
                'cashier' => 'Ana Reyes',
                'discount_label' => null,
                'subtotal' => '800.00',
                'discount' => '0.00',
                'total' => '800.00',
                'cash_tendered' => '1000.00',
                'status' => 'completed',
                'void_reason' => null,
                'items' => [
                    ['service' => 'Foot Spa', 'technician' => 'Liza Mendoza', 'qty' => 1, 'unit_price' => '500.00', 'line_total' => '500.00', 'commission' => '50.00'],
                    ['service' => 'Pedicure', 'technician' => 'Ana Dela Cruz', 'qty' => 1, 'unit_price' => '300.00', 'line_total' => '300.00', 'commission' => '30.00'],
                ],
            ],
        ];
    }
}
