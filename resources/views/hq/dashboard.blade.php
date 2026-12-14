<x-layouts.app title="Executive Dashboard" portal="hq">
    @php
        $topBranchSummary = $dashboard['topBranch'];
        $topBranch = $topBranchSummary['top_branch'];
        $kpis = $dashboard['kpis'];
        $lowStockWatchlist = $dashboard['lowStockWatchlist'];
        $recentTransactions = $dashboard['recentTransactions'];
        $categorySplits = $dashboard['categorySplits'];
        $chartConfig = $dashboard['chartConfig'];
    @endphp

    <div class="space-y-8">
        {{-- Group 1: Overview Metrics + Top Performing Branch (Last 7 Days) --}}
        <section class="space-y-4">
            <x-ui.section-heading eyebrow="Overview" title="Network Snapshot">
                <x-slot:actions>
                    <a href="{{ route('hq.reports.index') }}" class="sig-btn-ghost inline-flex items-center gap-2 rounded-xl px-4 py-2 text-xs font-medium">
                        <x-ui.icon name="reports" class="h-4 w-4 text-gold-accent" />
                        <span>Reports</span>
                    </a>
                    <a href="{{ route('hq.branches.index') }}" class="sig-btn-gold inline-flex items-center gap-2 rounded-xl px-4 py-2 text-xs">
                        <x-ui.icon name="branches" class="h-4 w-4" />
                        <span>Branches</span>
                    </a>
                </x-slot:actions>
            </x-ui.section-heading>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($kpis as $kpi)
                    <x-ui.stat-card
                        :label="$kpi['label']"
                        :value="$kpi['value']"
                        :icon="$kpi['icon']"
                        :badge="$kpi['badge']"
                        :badgeTone="$kpi['tone']"
                    />
                @endforeach
            </div>

            {{-- Single Top Branch by Revenue (Last 7 Days) --}}
            <div class="sig-card rounded-2xl px-5 py-4">
                @if ($topBranch)
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-[11px] font-semibold uppercase tracking-[0.16em] text-theme-muted">
                                    Top Branch · Last 30 Days ({{ $topBranchSummary['window_label'] }})
                                </span>
                                <span class="rounded-md bg-gold-soft px-2 py-0.5 font-mono text-[11px] font-semibold text-gold-accent">
                                    {{ $topBranch['code'] }}
                                </span>
                                <span class="truncate text-xs font-medium text-theme-secondary">{{ $topBranch['name'] }}</span>
                            </div>
                            <div class="flex flex-wrap items-baseline gap-3">
                                <p class="font-display text-2xl font-semibold tabular-nums text-theme-primary">
                                    {{ $topBranch['formatted_revenue'] }}
                                </p>
                                <span class="text-xs text-theme-muted tabular-nums">
                                    {{ $topBranch['share'] }} of 7-day sales · {{ $topBranch['transaction_count'] }} completed
                                </span>
                                @if ($topBranchSummary['is_tied'])
                                    <span class="text-xs text-gold-accent">
                                        Tied with {{ collect($topBranchSummary['tied_branches'])->pluck('code')->reject(fn (string $code): bool => $code === $topBranch['code'])->implode(', ') }}
                                    </span>
                                @endif
                            </div>
                        </div>
                        <x-ui.low-stock-badge status="low" :label="$topBranch['alerts'].' alerts'" />
                    </div>
                @else
                    <div class="flex items-center justify-between gap-4">
                        <div class="space-y-1">
                            <p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-theme-muted">
                                Top Branch · Last 7 Days ({{ $topBranchSummary['window_label'] }})
                            </p>
                            <p class="text-sm text-theme-secondary">No completed sales recorded in the last 7 days.</p>
                        </div>
                        <x-ui.low-stock-badge status="low" label="0 alerts" />
                    </div>
                @endif
            </div>
        </section>

        {{-- Group 2: Revenue Analytics --}}
        <section class="space-y-4">
            <x-ui.section-heading eyebrow="Analytics" title="Sales & Service Mix" />

            <div class="grid grid-cols-1 gap-5 xl:grid-cols-5">
                <x-ui.card
                    title="Daily Revenue"
                    class="xl:col-span-3"
                    x-data="hqBranchRevenueChart(@js($chartConfig))"
                >
                    <x-slot:actions>
                        <div class="inline-flex rounded-xl border border-theme bg-theme-elevated p-0.5 text-xs">
                            <button
                                type="button"
                                x-on:click="setRange('days7')"
                                :class="range === 'days7' ? 'bg-gold-soft text-gold-accent border border-theme-strong' : 'text-theme-secondary border border-transparent'"
                                class="rounded-lg px-2.5 py-1 font-medium cursor-pointer transition"
                            >
                                7D
                            </button>
                            <button
                                type="button"
                                x-on:click="setRange('days14')"
                                :class="range === 'days14' ? 'bg-gold-soft text-gold-accent border border-theme-strong' : 'text-theme-secondary border border-transparent'"
                                class="rounded-lg px-2.5 py-1 font-medium cursor-pointer transition"
                            >
                                14D
                            </button>
                        </div>
                    </x-slot:actions>

                    <div class="relative h-64 w-full">
                        <canvas x-ref="canvas" aria-label="Cross-branch daily revenue chart"></canvas>
                    </div>
                </x-ui.card>

                <x-ui.card title="Category Split" class="xl:col-span-2">
                    <div x-data="hqCategoryChart(@js($chartConfig['categories']))" class="space-y-4">
                        <div class="relative mx-auto h-48 w-48">
                            <canvas x-ref="canvas" aria-label="Revenue by service category"></canvas>
                        </div>

                        <div class="space-y-2 border-t border-theme pt-3">
                            @forelse ($categorySplits as $split)
                                <div class="flex items-center justify-between text-xs">
                                    <span class="text-theme-secondary">{{ $split['name'] }}</span>
                                    <div class="flex items-center gap-3 tabular-nums">
                                        <span class="text-theme-muted">{{ $split['pct'] }}</span>
                                        <span class="font-semibold text-theme-primary">{{ $split['formatted'] }}</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-center text-xs text-theme-muted">No completed category sales yet.</p>
                            @endforelse
                        </div>
                    </div>
                </x-ui.card>
            </div>
        </section>

        {{-- Group 3: Operations & Activity --}}
        <section class="space-y-4">
            <x-ui.section-heading eyebrow="Operations" title="Alerts & Recent Activity" />

            <div class="grid grid-cols-1 gap-5 xl:grid-cols-12">
                <x-ui.card title="Low-Stock Watchlist" class="xl:col-span-5">
                    <x-slot:actions>
                        <a href="{{ route('hq.products.index') }}" class="text-xs font-medium text-gold-accent hover:underline">
                            View all →
                        </a>
                    </x-slot:actions>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-theme">
                                    <th class="pb-2.5 text-left text-xs font-medium text-theme-muted">Branch</th>
                                    <th class="pb-2.5 text-left text-xs font-medium text-theme-muted">Product</th>
                                    <th class="pb-2.5 text-right text-xs font-medium text-theme-muted">Qty</th>
                                    <th class="pb-2.5 text-right text-xs font-medium text-theme-muted">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-theme">
                                @forelse ($lowStockWatchlist as $item)
                                    <tr class="hover:bg-theme-elevated/45 transition">
                                        <td class="py-3 pr-3">
                                            <span class="rounded-md bg-gold-soft px-2 py-0.5 font-mono text-xs font-semibold text-gold-accent">
                                                {{ $item['branch'] }}
                                            </span>
                                        </td>
                                        <td class="py-3 pr-3 font-medium text-theme-primary">{{ $item['product'] }}</td>
                                        <td class="py-3 pr-3 text-right tabular-nums text-theme-secondary">{{ $item['qty'] }}</td>
                                        <td class="py-3 text-right">
                                            <x-ui.low-stock-badge :status="$item['status']" />
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="py-6 text-center text-xs text-theme-muted">
                                            All branch stock levels are above threshold.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-ui.card>

                <x-ui.card title="Recent Transactions" class="xl:col-span-7">
                    <x-slot:actions>
                        <a href="{{ route('hq.reports.index') }}" class="text-xs font-medium text-gold-accent hover:underline">
                            View all →
                        </a>
                    </x-slot:actions>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-theme">
                                    <th class="pb-2.5 text-left text-xs font-medium text-theme-muted">Ref</th>
                                    <th class="pb-2.5 text-left text-xs font-medium text-theme-muted">Branch</th>
                                    <th class="pb-2.5 text-left text-xs font-medium text-theme-muted">Services</th>
                                    <th class="pb-2.5 text-right text-xs font-medium text-theme-muted">Amount</th>
                                    <th class="pb-2.5 text-right text-xs font-medium text-theme-muted">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-theme">
                                @forelse ($recentTransactions as $tx)
                                    <tr class="hover:bg-theme-elevated/45 transition">
                                        <td class="py-3 pr-3 font-mono text-xs text-theme-muted whitespace-nowrap">{{ $tx['ref'] }}</td>
                                        <td class="py-3 pr-3">
                                            <span class="rounded-md bg-gold-soft px-2 py-0.5 font-mono text-xs font-semibold text-gold-accent">
                                                {{ $tx['branch'] }}
                                            </span>
                                        </td>
                                        <td class="py-3 pr-3 max-w-[200px] truncate text-theme-primary">{{ $tx['service'] }}</td>
                                        <td class="py-3 pr-3 text-right font-semibold tabular-nums text-theme-primary whitespace-nowrap">
                                            {{ $tx['amount'] }}
                                        </td>
                                        <td class="py-3 text-right">
                                            <x-ui.status-badge :status="$tx['status']" />
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="py-6 text-center text-xs text-theme-muted">
                                            No transactions recorded yet.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-ui.card>
            </div>
        </section>
    </div>

    @pushOnce('scripts')
        <script>
            window.hqBranchRevenueChart = function (config) {
                let chart = null;
                let themeListener = null;

                return {
                    range: 'days7',
                    init() {
                        const renderChart = () => {
                            if (!this.$refs.canvas || typeof window.Chart === 'undefined') {
                                return;
                            }

                            const p = window.signatureThemePalette ? window.signatureThemePalette() : {};
                            const palette = [p.gold, p.champagne, p.emerald, '#9d7636', '#7b756b'];
                            const set = config[this.range];

                            if (chart) {
                                chart.destroy();
                            }

                            chart = new window.Chart(this.$refs.canvas, {
                                type: 'bar',
                                data: {
                                    labels: set.labels,
                                    datasets: (set.datasets || []).map((ds, idx) => ({
                                        label: ds.label,
                                        data: ds.data,
                                        backgroundColor: palette[idx % palette.length],
                                        borderRadius: 6,
                                        borderSkipped: false,
                                    })),
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    plugins: {
                                        legend: {
                                            labels: {
                                                color: p.legend,
                                                boxWidth: 10,
                                                usePointStyle: true,
                                                pointStyle: 'circle',
                                                font: { family: 'DM Sans', size: 11 },
                                            },
                                        },
                                        tooltip: {
                                            callbacks: {
                                                label: (ctx) => ` ${ctx.dataset.label}: ₱ ${Number(ctx.parsed.y).toLocaleString('en-PH', { minimumFractionDigits: 2 })}`,
                                            },
                                        },
                                    },
                                    scales: {
                                        x: {
                                            ticks: { color: p.tick, font: { family: 'DM Sans', size: 11 } },
                                            grid: { display: false },
                                        },
                                        y: {
                                            ticks: {
                                                color: p.tick,
                                                font: { family: 'DM Sans', size: 11 },
                                                callback: (v) => `₱${(v / 1000).toFixed(0)}k`,
                                            },
                                            grid: { color: p.grid },
                                        },
                                    },
                                },
                            });
                        };

                        renderChart();
                        themeListener = () => renderChart();
                        window.addEventListener('signature:theme-changed', themeListener);
                    },
                    setRange(nextRange) {
                        this.range = nextRange;
                        const set = config[this.range];
                        if (chart && set) {
                            chart.data.labels = set.labels;
                            (set.datasets || []).forEach((ds, idx) => {
                                if (chart.data.datasets[idx]) {
                                    chart.data.datasets[idx].data = ds.data;
                                }
                            });
                            chart.update();
                        }
                    },
                    destroy() {
                        if (themeListener) {
                            window.removeEventListener('signature:theme-changed', themeListener);
                        }
                        if (chart) {
                            chart.destroy();
                        }
                    },
                };
            };

            window.hqCategoryChart = function (categoryData) {
                let chart = null;
                let themeListener = null;

                return {
                    init() {
                        const renderChart = () => {
                            if (!this.$refs.canvas || typeof window.Chart === 'undefined') {
                                return;
                            }

                            const p = window.signatureThemePalette ? window.signatureThemePalette() : {};

                            if (chart) {
                                chart.destroy();
                            }

                            chart = new window.Chart(this.$refs.canvas, {
                                type: 'doughnut',
                                data: {
                                    labels: categoryData.labels,
                                    datasets: [
                                        {
                                            data: categoryData.values,
                                            backgroundColor: [p.gold, p.champagne, p.emerald, '#9d7636', '#7b756b'],
                                            borderColor: p.surface,
                                            borderWidth: 3,
                                            hoverOffset: 6,
                                        },
                                    ],
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    cutout: '66%',
                                    plugins: {
                                        legend: { display: false },
                                        tooltip: {
                                            callbacks: {
                                                label: (ctx) => ` ${ctx.label}: ₱ ${Number(ctx.parsed).toLocaleString('en-PH', { minimumFractionDigits: 2 })}`,
                                            },
                                        },
                                    },
                                },
                            });
                        };

                        renderChart();
                        themeListener = () => renderChart();
                        window.addEventListener('signature:theme-changed', themeListener);
                    },
                    destroy() {
                        if (themeListener) {
                            window.removeEventListener('signature:theme-changed', themeListener);
                        }
                        if (chart) {
                            chart.destroy();
                        }
                    },
                };
            };
        </script>
    @endPushOnce
</x-layouts.app>
