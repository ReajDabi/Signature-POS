<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Models\BranchInventory;
use App\Models\Commission;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class ManagerDashboardService
{
    private const TIMEZONE = 'Asia/Manila';

    /** @return array<string, mixed> */
    public function getDashboardData(?CarbonInterface $asOf = null): array
    {
        $hasData = Transaction::query()->exists()
            || BranchInventory::query()->exists()
            || Technician::query()->exists();

        if (! $hasData) {
            return $this->fallbackDashboard();
        }

        $now = ($asOf ? CarbonImmutable::instance($asOf) : CarbonImmutable::now(self::TIMEZONE))
            ->setTimezone(self::TIMEZONE);

        $todayStart = $now->startOfDay();
        $todayEnd = $now->endOfDay();
        $mtdStart = $now->startOfMonth()->startOfDay();

        $todayTransactions = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->get(['total']);

        $todayRevenue = '0.00';
        foreach ($todayTransactions as $tx) {
            $todayRevenue = Money::add($todayRevenue, (string) $tx->total);
        }

        $mtdTransactions = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$mtdStart, $todayEnd])
            ->get(['total']);

        $mtdRevenue = '0.00';
        foreach ($mtdTransactions as $tx) {
            $mtdRevenue = Money::add($mtdRevenue, (string) $tx->total);
        }

        $inventories = BranchInventory::query()
            ->with('product:id,name,unit')
            ->orderByRaw('CASE WHEN qty_on_hand <= low_stock_threshold THEN 0 ELSE 1 END')
            ->orderBy('qty_on_hand')
            ->get();

        $lowOnlyCount = 0;
        $outCount = 0;
        foreach ($inventories as $inv) {
            if (Money::compare((string) $inv->qty_on_hand, '0.00') <= 0) {
                $outCount++;
            } elseif ($inv->isLow()) {
                $lowOnlyCount++;
            }
        }
        $alertTotal = $lowOnlyCount + $outCount;

        $lowStockItems = $inventories
            ->take(5)
            ->map(function (BranchInventory $inv): array {
                $status = Money::compare((string) $inv->qty_on_hand, '0.00') <= 0
                    ? 'out'
                    : ($inv->isLow() ? 'low' : 'ok');

                return [
                    'product' => $inv->product?->name ?? 'Product',
                    'qty' => Money::round((string) $inv->qty_on_hand),
                    'min' => Money::round((string) $inv->low_stock_threshold),
                    'unit' => $inv->product?->unit ?? 'unit',
                    'status' => $status,
                ];
            })
            ->values()
            ->all();

        if ($lowStockItems === []) {
            $lowStockItems = $this->fallbackDashboard()['lowStockItems'];
        }

        $unpaidCommissions = Commission::query()
            ->where('is_paid', false)
            ->get(['technician_id', 'amount']);

        $unpaidTotal = '0.00';
        $unpaidByTech = [];
        foreach ($unpaidCommissions as $comm) {
            $amt = (string) $comm->amount;
            $unpaidTotal = Money::add($unpaidTotal, $amt);
            $techId = (int) $comm->technician_id;
            $unpaidByTech[$techId] = Money::add($unpaidByTech[$techId] ?? '0.00', $amt);
        }

        $unpaidTechCount = count($unpaidByTech);

        $recentTransactions = Transaction::query()
            ->with(['cashier:id,name', 'items.service:id,name'])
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
                    'time' => $tx->created_at?->timezone(self::TIMEZONE)->format('h:i A') ?? '',
                    'cashier' => $tx->cashier?->name ?? 'Cashier',
                    'services' => $services !== '' ? $services : '—',
                    'amount' => $this->formatPeso((string) $tx->total),
                    'status' => $tx->status->value,
                ];
            })
            ->values()
            ->all();

        $topTechnicians = Technician::query()
            ->where('is_active', true)
            ->withCount('transactionItems')
            ->orderBy('name')
            ->get()
            ->map(function (Technician $tech) use ($unpaidByTech): array {
                $unpaid = $unpaidByTech[$tech->id] ?? '0.00';

                return [
                    'name' => $tech->name,
                    'rate' => rtrim(rtrim(Money::round((string) $tech->commission_rate), '0'), '.').'%',
                    'items' => (int) $tech->transaction_items_count,
                    'unpaid_raw' => $unpaid,
                    'unpaid' => $this->formatPeso($unpaid),
                ];
            })
            ->sort(fn (array $a, array $b): int => Money::compare($b['unpaid_raw'], $a['unpaid_raw']) ?: ($b['items'] <=> $a['items']))
            ->take(4)
            ->values()
            ->all();

        return [
            'kpis' => [
                [
                    'label' => 'Sales (Today)',
                    'value' => $this->formatPeso($todayRevenue),
                    'hint' => $todayTransactions->count().' checkout'.($todayTransactions->count() === 1 ? '' : 's'),
                    'icon' => 'cash',
                    'badge' => 'Today',
                    'tone' => 'emerald',
                ],
                [
                    'label' => 'Revenue (MTD)',
                    'value' => $this->formatPeso($mtdRevenue),
                    'hint' => $mtdTransactions->count().' completed',
                    'icon' => 'reports',
                    'badge' => $now->format('M Y'),
                    'tone' => 'gold',
                ],
                [
                    'label' => 'Low Stock Alerts',
                    'value' => (string) $alertTotal,
                    'hint' => "{$lowOnlyCount} low · {$outCount} critical",
                    'icon' => 'alert',
                    'badge' => $alertTotal > 0 ? 'Restock Due' : 'Healthy',
                    'tone' => $alertTotal > 0 ? 'amber' : 'emerald',
                ],
                [
                    'label' => 'Unpaid Commissions',
                    'value' => $this->formatPeso($unpaidTotal),
                    'hint' => $unpaidTechCount.' technician'.($unpaidTechCount === 1 ? '' : 's'),
                    'icon' => 'technicians',
                    'badge' => $unpaidTechCount > 0 ? 'Pending' : 'Settled',
                    'tone' => $unpaidTechCount > 0 ? 'amber' : 'emerald',
                ],
            ],
            'lowStockItems' => $lowStockItems,
            'recentTransactions' => $recentTransactions,
            'topTechnicians' => $topTechnicians,
            'chartConfig' => $this->buildChartConfig($now, $mtdStart, $todayEnd),
        ];
    }

    /** @return array<string, mixed> */
    private function buildChartConfig(CarbonImmutable $now, CarbonImmutable $mtdStart, CarbonImmutable $todayEnd): array
    {
        $days14Start = $now->subDays(13)->startOfDay();

        $txRows = Transaction::query()
            ->where('status', TransactionStatus::Completed->value)
            ->whereBetween('created_at', [$days14Start, $todayEnd])
            ->get(['total', 'created_at']);

        $byDate = [];
        foreach ($txRows as $tx) {
            $key = CarbonImmutable::instance($tx->created_at)->setTimezone(self::TIMEZONE)->format('Y-m-d');
            $byDate[$key] = Money::add($byDate[$key] ?? '0.00', (string) $tx->total);
        }

        $series = function (int $days) use ($now, $byDate): array {
            $labels = [];
            $revenue = [];
            for ($offset = $days - 1; $offset >= 0; $offset--) {
                $day = $now->subDays($offset);
                $labels[] = $day->format('M j');
                $revenue[] = (float) ($byDate[$day->format('Y-m-d')] ?? '0.00');
            }

            return ['labels' => $labels, 'revenue' => $revenue];
        };

        $mtdItems = TransactionItem::query()
            ->with('service:id,name')
            ->whereHas('transaction', function ($q) use ($mtdStart, $todayEnd): void {
                $q->where('status', TransactionStatus::Completed->value)
                    ->whereBetween('created_at', [$mtdStart, $todayEnd]);
            })
            ->get(['service_id', 'line_total']);

        $byService = [];
        foreach ($mtdItems as $item) {
            $name = $item->service?->name ?? 'Service';
            $byService[$name] = Money::add($byService[$name] ?? '0.00', (string) $item->line_total);
        }

        arsort($byService);
        $topFive = array_slice($byService, 0, 5, true);

        return [
            'days7' => $series(7),
            'days14' => $series(14),
            'categories' => [
                'labels' => array_keys($topFive),
                'values' => array_map(static fn (string $v): float => (float) $v, array_values($topFive)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fallbackDashboard(): array
    {
        return [
            'kpis' => [
                ['label' => 'Sales (Today)', 'value' => '₱ 8,150.00', 'hint' => '14 checkouts', 'icon' => 'cash', 'badge' => '+9.2%', 'tone' => 'emerald'],
                ['label' => 'Revenue (MTD)', 'value' => '₱ 121,450.00', 'hint' => '42.6% of network', 'icon' => 'reports', 'badge' => 'On Track', 'tone' => 'gold'],
                ['label' => 'Low Stock Alerts', 'value' => '3', 'hint' => '2 low · 1 critical', 'icon' => 'alert', 'badge' => 'Restock Due', 'tone' => 'amber'],
                ['label' => 'Unpaid Commissions', 'value' => '₱ 4,840.00', 'hint' => '4 technicians', 'icon' => 'technicians', 'badge' => 'Pending', 'tone' => 'amber'],
            ],
            'lowStockItems' => [
                ['product' => 'Rebond Cream', 'qty' => '2.00', 'min' => '2.00', 'unit' => 'jar', 'status' => 'low'],
                ['product' => 'Hair Color Tube', 'qty' => '7.00', 'min' => '10.00', 'unit' => 'tube', 'status' => 'low'],
                ['product' => 'Nail Polish Remover', 'qty' => '0.00', 'min' => '3.00', 'unit' => 'bottle', 'status' => 'out'],
                ['product' => 'Cuticle Oil', 'qty' => '6.00', 'min' => '4.00', 'unit' => 'bottle', 'status' => 'ok'],
            ],
            'recentTransactions' => [
                ['ref' => 'TX-TCC-041', 'time' => '11:42 AM', 'cashier' => 'Ana Reyes', 'services' => 'Rebond, Hair Serum Care', 'amount' => '₱ 2,850.00', 'status' => 'completed'],
                ['ref' => 'TX-TCC-040', 'time' => '11:15 AM', 'cashier' => 'Ana Reyes', 'services' => 'Gel Polish', 'amount' => '₱ 450.00', 'status' => 'voided'],
                ['ref' => 'TX-TCC-039', 'time' => '10:34 AM', 'cashier' => 'Ana Reyes', 'services' => 'Haircut (Women)', 'amount' => '₱ 350.00', 'status' => 'completed'],
                ['ref' => 'TX-TCC-038', 'time' => '09:50 AM', 'cashier' => 'Ana Reyes', 'services' => 'Hair Color (Full)', 'amount' => '₱ 1,800.00', 'status' => 'completed'],
                ['ref' => 'TX-TCC-037', 'time' => '09:18 AM', 'cashier' => 'Ana Reyes', 'services' => 'Foot Spa, Pedicure', 'amount' => '₱ 800.00', 'status' => 'completed'],
            ],
            'topTechnicians' => [
                ['name' => 'Maria Santos', 'rate' => '15%', 'items' => 24, 'unpaid' => '₱ 2,280.00'],
                ['name' => 'Jun Reyes', 'rate' => '12%', 'items' => 19, 'unpaid' => '₱ 1,420.00'],
                ['name' => 'Ana Dela Cruz', 'rate' => '10%', 'items' => 16, 'unpaid' => '₱ 720.00'],
                ['name' => 'Liza Mendoza', 'rate' => '10%', 'items' => 12, 'unpaid' => '₱ 420.00'],
            ],
            'chartConfig' => [
                'days7' => [
                    'labels' => ['Nov 20', 'Nov 21', 'Nov 22', 'Nov 23', 'Nov 24', 'Nov 25', 'Nov 26'],
                    'revenue' => [12800, 15200, 11400, 16900, 14300, 17100, 13500],
                ],
                'days14' => [
                    'labels' => ['Nov 13', 'Nov 15', 'Nov 17', 'Nov 19', 'Nov 21', 'Nov 23', 'Nov 26'],
                    'revenue' => [11900, 13400, 14100, 12600, 15200, 16900, 13500],
                ],
                'categories' => [
                    'labels' => ['Hair Color (Full)', 'Rebond', 'Gel Polish', 'Foot Spa', 'Haircut'],
                    'values' => [37800, 32500, 22950, 16500, 11700],
                ],
            ],
        ];
    }

    private function formatPeso(string $amount): string
    {
        return '₱ '.number_format((float) $amount, 2);
    }
}
