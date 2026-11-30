<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class HqDashboardService
{
    private const TIMEZONE = 'Asia/Manila';

    /**
     * Build the full executive dashboard payload for HQ.
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(?CarbonInterface $asOf = null): array
    {
        $now = $this->manilaNow($asOf);
        $topBranchSummary = $this->topBranchLast7Days($now);

        $mtdStart = $now->startOfMonth()->startOfDay();
        $mtdEnd = $now->endOfDay();

        $mtdTransactions = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$mtdStart, $mtdEnd])
            ->get(['id', 'branch_id', 'total']);

        $mtdRevenue = '0.00';
        foreach ($mtdTransactions as $tx) {
            $mtdRevenue = Money::add($mtdRevenue, (string) $tx->total);
        }

        $activeBranches = Branch::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $activeBranchIds = $activeBranches->pluck('id')->all();

        $lowStockItems = $activeBranchIds === []
            ? collect()
            : BranchInventory::query()
                ->with(['branch:id,code', 'product:id,name'])
                ->whereIn('branch_id', $activeBranchIds)
                ->whereColumn('qty_on_hand', '<=', 'low_stock_threshold')
                ->orderBy('qty_on_hand')
                ->get();

        $outOfStockCount = $lowStockItems
            ->filter(fn (BranchInventory $inv): bool => Money::compare((string) $inv->qty_on_hand, '0.00') <= 0)
            ->count();

        $lowStockWatchlist = $lowStockItems
            ->take(5)
            ->map(function (BranchInventory $inv): array {
                $isOut = Money::compare((string) $inv->qty_on_hand, '0.00') <= 0;

                return [
                    'branch' => $inv->branch?->code ?? '—',
                    'product' => $inv->product?->name ?? 'Product',
                    'qty' => number_format((float) $inv->qty_on_hand, 2),
                    'status' => $isOut ? 'out' : 'low',
                ];
            })
            ->values()
            ->all();

        $recentTransactions = Transaction::query()
            ->with(['branch:id,code', 'items.service:id,name'])
            ->latest('created_at')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(function (Transaction $tx): array {
                $services = $tx->items
                    ->map(fn (TransactionItem $item): ?string => $item->service?->name)
                    ->filter()
                    ->unique()
                    ->implode(', ');

                return [
                    'ref' => $tx->reference,
                    'branch' => $tx->branch?->code ?? '—',
                    'service' => $services !== '' ? $services : '—',
                    'amount' => $this->formatPeso((string) $tx->total),
                    'status' => $tx->status->value,
                ];
            })
            ->values()
            ->all();

        return [
            'topBranch' => $topBranchSummary,
            'kpis' => [
                [
                    'label' => 'Revenue (MTD)',
                    'value' => $this->formatPeso($mtdRevenue),
                    'icon' => 'cash',
                    'badge' => $now->format('M Y'),
                    'tone' => 'emerald',
                ],
                [
                    'label' => 'Transactions',
                    'value' => number_format($mtdTransactions->count()),
                    'icon' => 'transactions',
                    'badge' => 'Completed',
                    'tone' => 'emerald',
                ],
                [
                    'label' => 'Branches',
                    'value' => (string) $activeBranches->count(),
                    'icon' => 'branches',
                    'badge' => 'Online',
                    'tone' => 'gold',
                ],
                [
                    'label' => 'Stock Alerts',
                    'value' => (string) $lowStockItems->count(),
                    'icon' => 'alert',
                    'badge' => $outOfStockCount.' Out',
                    'tone' => $lowStockItems->count() > 0 ? 'rose' : 'emerald',
                ],
            ],
            'lowStockWatchlist' => $lowStockWatchlist,
            'recentTransactions' => $recentTransactions,
            'categorySplits' => $this->buildCategorySplits($mtdStart, $mtdEnd, $mtdRevenue),
            'chartConfig' => $this->buildChartConfig($now, $activeBranches),
        ];
    }

    /**
     * Return only the top performing branch by completed revenue over the last 7 rolling days
     * using Asia/Manila day boundaries. Handles ties deterministically and empty sales gracefully.
     *
     * @return array{
     *     top_branch: array{id: int, code: string, name: string, revenue: string, formatted_revenue: string, transaction_count: int, share: string, alerts: int}|null,
     *     is_tied: bool,
     *     tied_branches: array<int, array{id: int, code: string, name: string, revenue: string}>,
     *     window_start: string,
     *     window_end: string,
     *     window_label: string
     * }
     */
    public function topBranchLast7Days(?CarbonInterface $asOf = null): array
    {
        $now = $this->manilaNow($asOf);
        $start = $now->subDays(6)->startOfDay();
        $end = $now->endOfDay();

        $branches = Branch::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        $transactions = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$start, $end])
            ->get(['branch_id', 'total']);

        $networkRevenue = '0.00';
        $revenueByBranch = [];
        $countByBranch = [];

        foreach ($transactions as $tx) {
            $branchId = (int) $tx->branch_id;
            $amount = (string) $tx->total;
            $revenueByBranch[$branchId] = Money::add($revenueByBranch[$branchId] ?? '0.00', $amount);
            $countByBranch[$branchId] = ($countByBranch[$branchId] ?? 0) + 1;
            $networkRevenue = Money::add($networkRevenue, $amount);
        }

        $alertCounts = BranchInventory::query()
            ->whereColumn('qty_on_hand', '<=', 'low_stock_threshold')
            ->selectRaw('branch_id, COUNT(*) as aggregate')
            ->groupBy('branch_id')
            ->pluck('aggregate', 'branch_id');

        $ranked = $branches
            ->map(function (Branch $branch) use ($revenueByBranch, $countByBranch, $alertCounts, $networkRevenue): array {
                $revenue = $revenueByBranch[$branch->id] ?? '0.00';

                return [
                    'id' => $branch->id,
                    'code' => $branch->code,
                    'name' => $branch->name,
                    'revenue' => $revenue,
                    'formatted_revenue' => $this->formatPeso($revenue),
                    'transaction_count' => $countByBranch[$branch->id] ?? 0,
                    'share' => $this->formatShare($revenue, $networkRevenue),
                    'alerts' => (int) ($alertCounts[$branch->id] ?? 0),
                ];
            })
            ->filter(fn (array $row): bool => Money::compare($row['revenue'], '0.00') > 0)
            ->sort(function (array $a, array $b): int {
                $revCmp = Money::compare($b['revenue'], $a['revenue']);
                if ($revCmp !== 0) {
                    return $revCmp;
                }

                $countCmp = $b['transaction_count'] <=> $a['transaction_count'];
                if ($countCmp !== 0) {
                    return $countCmp;
                }

                $codeCmp = strcmp($a['code'], $b['code']);
                if ($codeCmp !== 0) {
                    return $codeCmp;
                }

                return $a['id'] <=> $b['id'];
            })
            ->values();

        if ($ranked->isEmpty()) {
            return [
                'top_branch' => null,
                'is_tied' => false,
                'tied_branches' => [],
                'window_start' => $start->toIso8601String(),
                'window_end' => $end->toIso8601String(),
                'window_label' => $start->format('M j').'–'.$end->format('M j, Y'),
            ];
        }

        /** @var array{id: int, code: string, name: string, revenue: string, formatted_revenue: string, transaction_count: int, share: string, alerts: int} $leader */
        $leader = $ranked->first();

        $tiedLeaders = $ranked
            ->filter(fn (array $row): bool => Money::compare($row['revenue'], $leader['revenue']) === 0)
            ->map(fn (array $row): array => [
                'id' => $row['id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'revenue' => $row['revenue'],
            ])
            ->values()
            ->all();

        return [
            'top_branch' => $leader,
            'is_tied' => count($tiedLeaders) > 1,
            'tied_branches' => $tiedLeaders,
            'window_start' => $start->toIso8601String(),
            'window_end' => $end->toIso8601String(),
            'window_label' => $start->format('M j').'–'.$end->format('M j, Y'),
        ];
    }

    private function manilaNow(?CarbonInterface $asOf): CarbonImmutable
    {
        return ($asOf ? CarbonImmutable::instance($asOf) : CarbonImmutable::now(self::TIMEZONE))
            ->setTimezone(self::TIMEZONE);
    }

    /**
     * @return array<int, array{name: string, formatted: string, pct: string}>
     */
    private function buildCategorySplits(CarbonImmutable $start, CarbonImmutable $end, string $totalRevenue): array
    {
        $items = TransactionItem::query()
            ->with('service:id,category')
            ->whereHas('transaction', function ($query) use ($start, $end): void {
                $query->where('status', TransactionStatus::Completed->value)
                    ->whereBetween('created_at', [$start, $end]);
            })
            ->get(['service_id', 'line_total']);

        $totals = [];
        foreach ($items as $item) {
            $category = $item->service?->category ?? 'Other';
            $totals[$category] = Money::add($totals[$category] ?? '0.00', (string) $item->line_total);
        }

        arsort($totals);

        $splits = [];
        foreach ($totals as $category => $amount) {
            $splits[] = [
                'name' => $category.' Services',
                'formatted' => $this->formatPeso($amount),
                'pct' => $this->formatShare($amount, $totalRevenue),
            ];
        }

        return $splits;
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function buildChartConfig(CarbonImmutable $now, Collection $branches): array
    {
        $days14Start = $now->subDays(13)->startOfDay();
        $end = $now->endOfDay();

        $transactions = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$days14Start, $end])
            ->get(['branch_id', 'total', 'created_at']);

        $byBranchAndDate = [];
        foreach ($transactions as $tx) {
            $dateKey = CarbonImmutable::instance($tx->created_at)->setTimezone(self::TIMEZONE)->format('Y-m-d');
            $branchId = (int) $tx->branch_id;
            $byBranchAndDate[$branchId][$dateKey] = Money::add(
                $byBranchAndDate[$branchId][$dateKey] ?? '0.00',
                (string) $tx->total,
            );
        }

        $buildSeries = function (int $days) use ($now, $branches, $byBranchAndDate): array {
            $dates = [];
            $labels = [];

            for ($offset = $days - 1; $offset >= 0; $offset--) {
                $day = $now->subDays($offset);
                $dates[] = $day->format('Y-m-d');
                $labels[] = $day->format('M j');
            }

            $datasets = $branches->map(function (Branch $branch) use ($dates, $byBranchAndDate): array {
                $values = [];
                foreach ($dates as $dateKey) {
                    $values[] = (float) ($byBranchAndDate[$branch->id][$dateKey] ?? '0.00');
                }

                return [
                    'label' => $branch->code,
                    'data' => $values,
                ];
            })->values()->all();

            return [
                'labels' => $labels,
                'datasets' => $datasets,
            ];
        };

        $categoryItems = TransactionItem::query()
            ->with('service:id,name')
            ->whereHas('transaction', function ($query) use ($now, $end): void {
                $query->where('status', TransactionStatus::Completed->value)
                    ->whereBetween('created_at', [$now->startOfMonth()->startOfDay(), $end]);
            })
            ->get(['service_id', 'line_total']);

        $serviceTotals = [];
        foreach ($categoryItems as $item) {
            $serviceName = $item->service?->name ?? 'Service';
            $serviceTotals[$serviceName] = Money::add($serviceTotals[$serviceName] ?? '0.00', (string) $item->line_total);
        }

        arsort($serviceTotals);
        $topFive = array_slice($serviceTotals, 0, 5, true);

        return [
            'days7' => $buildSeries(7),
            'days14' => $buildSeries(14),
            'categories' => [
                'labels' => array_keys($topFive),
                'values' => array_map(static fn (string $v): float => (float) $v, array_values($topFive)),
            ],
        ];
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

        $pct = bcdiv(bcmul($part, '100', 4), $whole, 1);

        return $pct.'%';
    }
}
