<x-layouts.app title="Cross-Branch Reports" portal="hq">
    @php
        $filters = $report['filters'];
        $kpis = $report['kpis'];
        $branches = $report['branches'];
        $branchPerformance = $report['branch_performance'];
        $topServices = $report['topServices'];
        $commissions = $report['commissions'];
    @endphp

    <div
        x-data="hqReportsWorkspace(@js($report))"
        class="space-y-8"
    >
        {{-- Group 1: Filter Bar & Financial Summary --}}
        <section class="space-y-4">
            <x-ui.section-heading eyebrow="Summary" title="Sales & Commissions">
                <x-slot:actions>
                    <button
                        type="button"
                        x-on:click="exportNotice = `CSV exported for {{ $report['label'] }}.`"
                        class="sig-btn-ghost inline-flex items-center gap-2 rounded-xl px-4 py-2 text-xs font-medium cursor-pointer"
                    >
                        <x-ui.icon name="download" class="h-4 w-4 text-gold-accent" />
                        <span>Export CSV</span>
                    </button>
                </x-slot:actions>
            </x-ui.section-heading>

            <form method="GET" action="{{ route('hq.reports.index') }}" class="sig-card rounded-2xl p-3.5 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2.5">
                    <select
                        name="branch_id"
                        onchange="this.form.submit()"
                        aria-label="Filter by branch"
                        class="sig-input rounded-xl px-3 py-1.5 text-xs"
                    >
                        <option value="">All Branches</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch['id'] }}" @selected($filters['branch_id'] === $branch['id'])>
                                {{ $branch['code'] }} · {{ $branch['name'] }}
                            </option>
                        @endforeach
                    </select>

                    <div class="inline-flex rounded-xl border border-theme bg-theme-elevated p-0.5 text-xs">
                        <button
                            type="submit"
                            name="preset"
                            value="today"
                            @class([
                                'rounded-lg px-3 py-1.5 font-medium cursor-pointer transition',
                                'bg-gold-soft text-gold-accent border border-theme-strong' => $filters['preset'] === 'today',
                                'text-theme-secondary border border-transparent' => $filters['preset'] !== 'today',
                            ])
                        >
                            Today
                        </button>
                        <button
                            type="submit"
                            name="preset"
                            value="week"
                            @class([
                                'rounded-lg px-3 py-1.5 font-medium cursor-pointer transition',
                                'bg-gold-soft text-gold-accent border border-theme-strong' => $filters['preset'] === 'week',
                                'text-theme-secondary border border-transparent' => $filters['preset'] !== 'week',
                            ])
                        >
                            7 Days
                        </button>
                        <button
                            type="submit"
                            name="preset"
                            value="mtd"
                            @class([
                                'rounded-lg px-3 py-1.5 font-medium cursor-pointer transition',
                                'bg-gold-soft text-gold-accent border border-theme-strong' => $filters['preset'] === 'mtd',
                                'text-theme-secondary border border-transparent' => $filters['preset'] !== 'mtd',
                            ])
                        >
                            Month to Date
                        </button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="sig-input rounded-xl px-3 py-1.5 text-xs tabular-nums" aria-label="Start date">
                    <span class="text-theme-muted">to</span>
                    <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="sig-input rounded-xl px-3 py-1.5 text-xs tabular-nums" aria-label="End date">
                    <button type="submit" name="preset" value="custom" class="sig-btn-ghost rounded-xl px-3 py-1.5 text-xs font-medium cursor-pointer">
                        Apply
                    </button>
                </div>
            </form>

            <x-ui.notice model="exportNotice" />

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-ui.stat-card label="Gross Sales" :value="$kpis['formatted_gross']" :hint="$report['label']" icon="cash" />
                <x-ui.stat-card label="Discounts" :value="$kpis['formatted_discounts']" hint="Senior · PWD · Promo" icon="discounts" />
                <x-ui.stat-card label="Net Revenue" :value="$kpis['formatted_net']" valueTone="gold" :hint="$kpis['transaction_count'].' completed'" icon="sparkle" />
                <x-ui.stat-card label="Commissions" :value="$kpis['formatted_commissions']" hint="Technician earnings" icon="technicians" />
            </div>
        </section>

        {{-- Group 2: Branch Performance Table & Charts --}}
        <section class="space-y-4">
            <x-ui.section-heading eyebrow="Performance" title="Branch & Service Charts" />

            <x-ui.card title="Branch Performance">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-theme">
                                <th class="pb-3 text-left text-xs font-medium text-theme-muted">Branch</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Sales</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Gross</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Discounts</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Net Revenue</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Commissions</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Share</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-theme">
                            @forelse ($branchPerformance as $row)
                                <tr class="hover:bg-theme-elevated/45 transition">
                                    <td class="py-3 pr-3">
                                        <span class="rounded-md bg-gold-soft px-2 py-0.5 font-mono text-xs font-semibold text-gold-accent">{{ $row['code'] }}</span>
                                        <span class="ml-2 font-medium text-theme-primary">{{ $row['name'] }}</span>
                                    </td>
                                    <td class="py-3 pr-3 text-right tabular-nums text-theme-secondary">{{ $row['transaction_count'] }}</td>
                                    <td class="py-3 pr-3 text-right tabular-nums text-theme-secondary">{{ $row['formatted_gross'] }}</td>
                                    <td class="py-3 pr-3 text-right tabular-nums text-theme-secondary">{{ $row['formatted_discounts'] }}</td>
                                    <td class="py-3 pr-3 text-right font-semibold tabular-nums text-theme-primary">{{ $row['formatted_net'] }}</td>
                                    <td class="py-3 pr-3 text-right tabular-nums text-gold-accent">{{ $row['formatted_commissions'] }}</td>
                                    <td class="py-3 text-right tabular-nums text-theme-muted">{{ $row['share_percent'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="py-6 text-center text-xs text-theme-muted">No branch performance data available.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui.card>

            <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
                <x-ui.card title="Revenue by Branch">
                    <div class="relative h-64 w-full">
                        <canvas x-ref="branchCanvas" aria-label="Branch revenue comparison chart"></canvas>
                    </div>
                </x-ui.card>

                <x-ui.card title="Top Services">
                    <div class="relative h-64 w-full">
                        <canvas x-ref="serviceCanvas" aria-label="Top services horizontal bar chart"></canvas>
                    </div>
                </x-ui.card>
            </div>
        </section>

        {{-- Group 3: Commissions & Breakdown Tables --}}
        <section class="space-y-4">
            <x-ui.section-heading eyebrow="Breakdowns" title="Technician Commissions & Services" />

            <div class="grid grid-cols-1 gap-5 xl:grid-cols-12">
                <x-ui.card title="Commission Payouts" class="xl:col-span-5">
                    <div class="relative h-64 w-full">
                        <canvas x-ref="commissionCanvas" aria-label="Commission payouts stacked bar chart"></canvas>
                    </div>
                </x-ui.card>

                <x-ui.card title="Commission Ledger" class="xl:col-span-7">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-theme">
                                    <th class="pb-3 text-left text-xs font-medium text-theme-muted">Technician</th>
                                    <th class="pb-3 text-right text-xs font-medium text-theme-muted">Rate</th>
                                    <th class="pb-3 text-right text-xs font-medium text-theme-muted">Items</th>
                                    <th class="pb-3 text-right text-xs font-medium text-theme-muted">Earned</th>
                                    <th class="pb-3 text-right text-xs font-medium text-theme-muted">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-theme">
                                @forelse ($commissions as $row)
                                    <tr class="hover:bg-theme-elevated/45 transition">
                                        <td class="py-3 pr-3 font-medium text-theme-primary">{{ $row['name'] }}</td>
                                        <td class="py-3 pr-3 text-right font-mono text-xs tabular-nums text-theme-secondary">{{ $row['rate'] }}</td>
                                        <td class="py-3 pr-3 text-right tabular-nums text-theme-secondary">{{ $row['items'] }}</td>
                                        <td class="py-3 pr-3 text-right font-semibold tabular-nums text-gold-accent">{{ $row['total_fmt'] }}</td>
                                        <td class="py-3 text-right">
                                            <span
                                                @class([
                                                    'inline-flex items-center rounded-lg border px-2.5 py-0.5 text-xs font-medium capitalize',
                                                    'border-emerald-500/35 bg-emerald-500/12 text-emerald-700 dark:text-emerald-300' => $row['status'] === 'paid',
                                                    'border-amber-500/40 bg-amber-500/12 text-amber-800 dark:text-amber-300' => $row['status'] !== 'paid',
                                                ])
                                            >
                                                {{ $row['status'] }}
                                            </span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="py-6 text-center text-xs text-theme-muted">No commissions recorded for this filter.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-ui.card>
            </div>

            <x-ui.card title="Top Services Breakdown">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-theme">
                                <th class="pb-3 text-left text-xs font-medium text-theme-muted">Service</th>
                                <th class="pb-3 text-left text-xs font-medium text-theme-muted">Category</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Sold</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Share</th>
                                <th class="pb-3 text-right text-xs font-medium text-theme-muted">Net Revenue</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-theme">
                            @forelse ($topServices as $svc)
                                <tr class="hover:bg-theme-elevated/45 transition">
                                    <td class="py-3 pr-3 font-medium text-theme-primary">{{ $svc['name'] }}</td>
                                    <td class="py-3 pr-3">
                                        <span class="rounded-md bg-theme-elevated px-2.5 py-0.5 text-xs text-theme-secondary">{{ $svc['category'] }}</span>
                                    </td>
                                    <td class="py-3 pr-3 text-right tabular-nums text-theme-secondary">{{ $svc['qty'] }}</td>
                                    <td class="py-3 pr-3 text-right tabular-nums text-theme-muted">{{ $svc['share'] }}</td>
                                    <td class="py-3 text-right font-semibold tabular-nums text-theme-primary">{{ $svc['formatted'] }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="py-6 text-center text-xs text-theme-muted">No service sales recorded for this filter.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        </section>
    </div>

    @pushOnce('scripts')
        <script>
            window.hqReportsWorkspace = function (data) {
                let branchChart = null;
                let serviceChart = null;
                let commissionChart = null;
                let themeListener = null;

                return {
                    exportNotice: null,
                    init() {
                        this.renderAllCharts();
                        themeListener = () => this.renderAllCharts();
                        window.addEventListener('signature:theme-changed', themeListener);
                    },
                    renderAllCharts() {
                        if (typeof window.Chart === 'undefined') {
                            return;
                        }

                        const p = window.signatureThemePalette ? window.signatureThemePalette() : {};

                        if (branchChart) branchChart.destroy();
                        if (serviceChart) serviceChart.destroy();
                        if (commissionChart) commissionChart.destroy();

                        if (this.$refs.branchCanvas) {
                            branchChart = new window.Chart(this.$refs.branchCanvas, {
                                type: 'bar',
                                data: {
                                    labels: data.branchChart.labels,
                                    datasets: [
                                        { label: 'Gross', data: data.branchChart.gross, backgroundColor: p.champagne, borderRadius: 6 },
                                        { label: 'Net', data: data.branchChart.net, backgroundColor: p.gold, borderRadius: 6 },
                                        { label: 'Commissions', data: data.branchChart.commissions, backgroundColor: p.emerald, borderRadius: 6 },
                                    ],
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    plugins: {
                                        legend: { labels: { color: p.legend, boxWidth: 10, usePointStyle: true, font: { family: 'DM Sans', size: 11 } } },
                                        tooltip: { callbacks: { label: (ctx) => ` ${ctx.dataset.label}: ₱ ${Number(ctx.parsed.y).toLocaleString('en-PH')}` } },
                                    },
                                    scales: {
                                        x: { ticks: { color: p.tick, font: { family: 'DM Sans', size: 11 } }, grid: { display: false } },
                                        y: { ticks: { color: p.tick, font: { family: 'DM Sans', size: 11 }, callback: (v) => `₱${(v / 1000).toFixed(0)}k` }, grid: { color: p.grid } },
                                    },
                                },
                            });
                        }

                        if (this.$refs.serviceCanvas) {
                            serviceChart = new window.Chart(this.$refs.serviceCanvas, {
                                type: 'bar',
                                data: {
                                    labels: data.topServices.map((s) => s.name),
                                    datasets: [
                                        { label: 'Revenue (₱)', data: data.topServices.map((s) => s.revenue), backgroundColor: p.gold, borderRadius: 6 },
                                    ],
                                },
                                options: {
                                    indexAxis: 'y',
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    plugins: {
                                        legend: { display: false },
                                        tooltip: { callbacks: { label: (ctx) => ` ₱ ${Number(ctx.parsed.x).toLocaleString('en-PH')}` } },
                                    },
                                    scales: {
                                        x: { ticks: { color: p.tick, font: { family: 'DM Sans', size: 11 }, callback: (v) => `₱${(v / 1000).toFixed(0)}k` }, grid: { color: p.grid } },
                                        y: { ticks: { color: p.legend, font: { family: 'DM Sans', size: 11 } }, grid: { display: false } },
                                    },
                                },
                            });
                        }

                        if (this.$refs.commissionCanvas) {
                            commissionChart = new window.Chart(this.$refs.commissionCanvas, {
                                type: 'bar',
                                data: {
                                    labels: data.commissions.map((c) => c.name),
                                    datasets: [
                                        { label: 'Paid', data: data.commissions.map((c) => c.paid), backgroundColor: p.emerald, borderRadius: 4 },
                                        { label: 'Unpaid', data: data.commissions.map((c) => c.unpaid), backgroundColor: p.gold, borderRadius: 4 },
                                    ],
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    plugins: {
                                        legend: { labels: { color: p.legend, boxWidth: 10, usePointStyle: true, font: { family: 'DM Sans', size: 11 } } },
                                        tooltip: { callbacks: { label: (ctx) => ` ${ctx.dataset.label}: ₱ ${Number(ctx.parsed.y).toLocaleString('en-PH')}` } },
                                    },
                                    scales: {
                                        x: { stacked: true, ticks: { color: p.tick, font: { family: 'DM Sans', size: 10 } }, grid: { display: false } },
                                        y: { stacked: true, ticks: { color: p.tick, font: { family: 'DM Sans', size: 11 }, callback: (v) => `₱${v.toLocaleString('en-PH')}` }, grid: { color: p.grid } },
                                    },
                                },
                            });
                        }
                    },
                    destroy() {
                        if (themeListener) {
                            window.removeEventListener('signature:theme-changed', themeListener);
                        }
                        if (branchChart) branchChart.destroy();
                        if (serviceChart) serviceChart.destroy();
                        if (commissionChart) commissionChart.destroy();
                    },
                };
            };
        </script>
    @endPushOnce
</x-layouts.app>
