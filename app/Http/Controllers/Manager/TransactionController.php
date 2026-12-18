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

        $initialTransactions = $rows
            ->map(fn (Transaction $tx): array => $this->mapTransaction($tx))
            ->values()
            ->all();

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
}
