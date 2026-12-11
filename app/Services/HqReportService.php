<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Models\Branch;
use App\Models\Commission;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class HqReportService
{
    private const TIMEZONE = 'Asia/Manila';

    /**
     * Build cross-branch or single-branch performance reports for HQ.
     *
     * @param  array{branch_id?: int|string|null, preset?: string|null, date_from?: string|null, date_to?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters = [], ?CarbonInterface $asOf = null): array
    {
        $now = ($asOf ? CarbonImmutable::instance($asOf) : CarbonImmutable::now(self::TIMEZONE))
            ->setTimezone(self::TIMEZONE);

        $branchId = isset($filters['branch_id']) && $filters['branch_id'] !== '' && $filters['branch_id'] !== null
            ? (int) $filters['branch_id']
            : null;

        [$preset, $start, $end] = $this->resolveWindow($filters, $now);

        $branches = Branch::query()
            ->orderBy('code')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'is_active']);

        $selectedBranch = $branchId !== null
            ? $branches->firstWhere('id', $branchId)
            : null;

        $transactionsQuery = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$start, $end]);

        if ($branchId !== null) {
            $transactionsQuery->where('branch_id', $branchId);
        }

        $transactions = $transactionsQuery->get(['id', 'branch_id', 'subtotal', 'discount', 'total']);
        $transactionIds = $transactions->pluck('id')->all();

        $commissions = $transactionIds === []
            ? collect()
            : Commission::query()
                ->whereHas('transactionItem', function ($query) use ($transactionIds): void {
                    $query->whereIn('transaction_id', $transactionIds);
                })
                ->with(['technician:id,name', 'transactionItem.transaction:id,branch_id'])
                ->get(['id', 'branch_id', 'transaction_item_id', 'technician_id', 'rate', 'amount', 'is_paid']);

        $grossTotal = '0.00';
        $discountTotal = '0.00';
        $netTotal = '0.00';
        $commissionTotal = '0.00';

        $branchGross = [];
        $branchDiscounts = [];
        $branchNet = [];
        $branchCounts = [];
        $branchCommissions = [];

        foreach ($transactions as $tx) {
            $bId = (int) $tx->branch_id;
            $sub = (string) $tx->subtotal;
            $disc = (string) $tx->discount;
            $net = (string) $tx->total;

            $grossTotal = Money::add($grossTotal, $sub);
            $discountTotal = Money::add($discountTotal, $disc);
            $netTotal = Money::add($netTotal, $net);

            $branchGross[$bId] = Money::add($branchGross[$bId] ?? '0.00', $sub);
            $branchDiscounts[$bId] = Money::add($branchDiscounts[$bId] ?? '0.00', $disc);
            $branchNet[$bId] = Money::add($branchNet[$bId] ?? '0.00', $net);
            $branchCounts[$bId] = ($branchCounts[$bId] ?? 0) + 1;
        }

        foreach ($commissions as $commission) {
            $bId = (int) $commission->branch_id;
            $amt = (string) $commission->amount;
            $commissionTotal = Money::add($commissionTotal, $amt);
            $branchCommissions[$bId] = Money::add($branchCommissions[$bId] ?? '0.00', $amt);
        }

        $targetBranches = $branchId !== null
            ? $branches->where('id', $branchId)->values()
            : $branches;

        $branchPerformance = $targetBranches->map(function (Branch $branch) use (
            $branchGross,
            $branchDiscounts,
            $branchNet,
            $branchCounts,
            $branchCommissions,
            $netTotal,
        ): array {
            $gross = $branchGross[$branch->id] ?? '0.00';
            $discounts = $branchDiscounts[$branch->id] ?? '0.00';
            $net = $branchNet[$branch->id] ?? '0.00';
            $comm = $branchCommissions[$branch->id] ?? '0.00';

            return [
                'branch_id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
                'is_active' => (bool) $branch->is_active,
                'transaction_count' => $branchCounts[$branch->id] ?? 0,
                'gross_sales' => $gross,
                'discounts' => $discounts,
                'net_revenue' => $net,
                'commissions' => $comm,
                'formatted_gross' => $this->formatPeso($gross),
                'formatted_discounts' => $this->formatPeso($discounts),
                'formatted_net' => $this->formatPeso($net),
                'formatted_commissions' => $this->formatPeso($comm),
                'share_percent' => $this->formatShare($net, $netTotal),
            ];
        })->values()->all();

        $topServices = $this->buildTopServices($transactionIds, $netTotal);
        $commissionLedger = $this->buildCommissionLedger($commissions, $branches);

        return [
            'filters' => [
                'branch_id' => $branchId,
                'preset' => $preset,
                'date_from' => $start->format('Y-m-d'),
                'date_to' => $end->format('Y-m-d'),
            ],
            'selected_branch' => $selectedBranch ? [
                'id' => $selectedBranch->id,
                'code' => $selectedBranch->code,
                'name' => $selectedBranch->name,
            ] : null,
            'branches' => $branches->map(fn (Branch $b): array => [
                'id' => $b->id,
                'code' => $b->code,
                'name' => $b->name,
            ])->values()->all(),
            'label' => $start->isSameDay($end)
                ? $start->format('M j, Y')
                : $start->format('M j').'–'.$end->format('M j, Y'),
            'kpis' => [
                'gross' => $grossTotal,
                'discounts' => $discountTotal,
                'net' => $netTotal,
                'commissions' => $commissionTotal,
                'transaction_count' => $transactions->count(),
                'formatted_gross' => $this->formatPeso($grossTotal),
                'formatted_discounts' => $this->formatPeso($discountTotal),
                'formatted_net' => $this->formatPeso($netTotal),
                'formatted_commissions' => $this->formatPeso($commissionTotal),
            ],
            'branch_performance' => $branchPerformance,
            'branchChart' => [
                'labels' => array_map(static fn (array $b): string => $b['code'].' · '.$b['name'], $branchPerformance),
                'gross' => array_map(static fn (array $b): float => (float) $b['gross_sales'], $branchPerformance),
                'net' => array_map(static fn (array $b): float => (float) $b['net_revenue'], $branchPerformance),
                'commissions' => array_map(static fn (array $b): float => (float) $b['commissions'], $branchPerformance),
            ],
            'topServices' => $topServices,
            'commissions' => $commissionLedger,
        ];
    }

    /**
     * @param  array{branch_id?: int|string|null, preset?: string|null, date_from?: string|null, date_to?: string|null}  $filters
     * @return array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}
     */
    private function resolveWindow(array $filters, CarbonImmutable $now): array
    {
        $preset = (string) ($filters['preset'] ?? '');
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;

        if ($preset === 'today') {
            return ['today', $now->startOfDay(), $now->endOfDay()];
        }

        if ($preset === 'week' || $preset === '7d') {
            return ['week', $now->subDays(6)->startOfDay(), $now->endOfDay()];
        }

        if ($preset === 'custom' && is_string($dateFrom) && is_string($dateTo) && $dateFrom !== '' && $dateTo !== '') {
            $start = CarbonImmutable::createFromFormat('Y-m-d', $dateFrom, self::TIMEZONE)->startOfDay();
            $end = CarbonImmutable::createFromFormat('Y-m-d', $dateTo, self::TIMEZONE)->endOfDay();

            return ['custom', $start, $end];
        }

        return ['mtd', $now->startOfMonth()->startOfDay(), $now->endOfDay()];
    }

    /**
     * @param  array<int, int>  $transactionIds
     * @return array<int, array{name: string, category: string, qty: int, revenue: float, raw_revenue: string, formatted: string, share: string}>
     */
    private function buildTopServices(array $transactionIds, string $netTotal): array
    {
        if ($transactionIds === []) {
            return [];
        }

        $items = TransactionItem::query()
            ->with('service:id,name,category')
            ->whereIn('transaction_id', $transactionIds)
            ->get(['service_id', 'qty', 'line_total']);

        $grouped = [];
        foreach ($items as $item) {
            $serviceId = (int) $item->service_id;
            if (! isset($grouped[$serviceId])) {
                $grouped[$serviceId] = [
                    'name' => $item->service?->name ?? 'Service #'.$serviceId,
                    'category' => $item->service?->category ?? 'General',
                    'qty' => 0,
                    'raw_revenue' => '0.00',
                ];
            }

            $grouped[$serviceId]['qty'] += (int) $item->qty;
            $grouped[$serviceId]['raw_revenue'] = Money::add(
                $grouped[$serviceId]['raw_revenue'],
                (string) $item->line_total,
            );
        }

        uasort($grouped, static fn (array $a, array $b): int => Money::compare($b['raw_revenue'], $a['raw_revenue']));

        $result = [];
        foreach ($grouped as $row) {
            $result[] = [
                'name' => $row['name'],
                'category' => $row['category'],
                'qty' => $row['qty'],
                'revenue' => (float) $row['raw_revenue'],
                'raw_revenue' => $row['raw_revenue'],
                'formatted' => $this->formatPeso($row['raw_revenue']),
                'share' => $this->formatShare($row['raw_revenue'], $netTotal),
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Commission>  $commissions
     * @param  Collection<int, Branch>  $branches
     * @return array<int, array{name: string, rate: string, items: int, paid: float, unpaid: float, raw_total: string, total_fmt: string, status: string}>
     */
    private function buildCommissionLedger($commissions, $branches): array
    {
        $branchCodes = $branches->pluck('code', 'id');
        $grouped = [];

        foreach ($commissions as $commission) {
            $techId = (int) $commission->technician_id;
            $branchCode = $branchCodes[$commission->branch_id] ?? '—';
            $key = $techId.'|'.$branchCode;

            if (! isset($grouped[$key])) {
                $techName = $commission->technician?->name ?? 'Technician #'.$techId;
                $grouped[$key] = [
                    'name' => $techName.' ('.$branchCode.')',
                    'rate' => rtrim(rtrim((string) $commission->rate, '12'), '.').'%',
                    'items' => 0,
                    'raw_paid' => '0.00',
                    'raw_unpaid' => '0.00',
                    'raw_total' => '0.00',
                ];
            }

            $amt = (string) $commission->amount;
            $grouped[$key]['items']++;
            $grouped[$key]['raw_total'] = Money::add($grouped[$key]['raw_total'], $amt);

            if ($commission->is_paid) {
                $grouped[$key]['raw_paid'] = Money::add($grouped[$key]['raw_paid'], $amt);
            } else {
                $grouped[$key]['raw_unpaid'] = Money::add($grouped[$key]['raw_unpaid'], $amt);
            }
        }

        uasort($grouped, static fn (array $a, array $b): int => Money::compare($b['raw_total'], $a['raw_total']));

        $result = [];
        foreach ($grouped as $row) {
            $hasUnpaid = Money::compare($row['raw_unpaid'], '0.00') > 0;
            $result[] = [
                'name' => $row['name'],
                'rate' => $row['rate'],
                'items' => $row['items'],
                'paid' => (float) $row['raw_paid'],
                'unpaid' => (float) $row['raw_unpaid'],
                'raw_total' => $row['raw_total'],
                'total_fmt' => $this->formatPeso($row['raw_total']),
                'status' => $hasUnpaid ? 'unpaid' : 'paid',
            ];
        }

        return $result;
    }

    private function formatPeso(string $amount): string
    {
        return '₱ '.number_format((float) $amount, 2);
    }

    private function formatShare(string $part, string $whole): string
    {
        if (Money::compare($whole, '0.00') <= 0) {
            return '0.0%';
        }

        return bcdiv(bcmul($part, '100', 4), $whole, 1).'%';
    }
}
