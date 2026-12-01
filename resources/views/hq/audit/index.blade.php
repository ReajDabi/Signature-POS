<x-layouts.app title="Audit Trail" portal="hq">
    @php
        $entries = $audit['entries'];
        $branches = $audit['branches'];
        $actions = $audit['actions'];
        $filters = $audit['filters'];
    @endphp

    <div
        x-data="{
            entries: @js($entries),
            search: @js($filters['search']),
            branchFilter: @js($filters['branch_id']),
            actionFilter: @js($filters['action']),
            dateFrom: @js($filters['date_from']),
            dateTo: @js($filters['date_to']),
            selectedEntry: null,
            get filtered() {
                const q = this.search.trim().toLowerCase();
                return this.entries.filter((e) => {
                    const matchQ = !q
                        || e.user_name.toLowerCase().includes(q)
                        || e.action_label.toLowerCase().includes(q)
                        || e.subject.toLowerCase().includes(q)
                        || e.summary.toLowerCase().includes(q)
                        || e.ip_address.toLowerCase().includes(q);
                    const matchBranch = this.branchFilter === 'all'
                        || (this.branchFilter === 'hq' && e.branch_id === null)
                        || String(e.branch_id) === String(this.branchFilter);
                    const matchAction = this.actionFilter === 'all' || e.action === this.actionFilter;
                    const matchFrom = !this.dateFrom || e.date >= this.dateFrom;
                    const matchTo = !this.dateTo || e.date <= this.dateTo;
                    return matchQ && matchBranch && matchAction && matchFrom && matchTo;
                });
            },
            actionBadgeClass(tone) {
                if (tone === 'danger') {
                    return 'border-rose-500/35 bg-rose-500/12 text-rose-700 dark:text-rose-300';
                }
                if (tone === 'success') {
                    return 'border-emerald-500/35 bg-emerald-500/12 text-emerald-700 dark:text-emerald-300';
                }
                return 'border-gold-500/35 bg-gold-soft text-gold-accent';
            },
            inspect(entry) {
                this.selectedEntry = entry;
                $dispatch('open-modal', 'audit-inspector');
            },
            resetFilters() {
                this.search = '';
                this.branchFilter = 'all';
                this.actionFilter = 'all';
                this.dateFrom = '';
                this.dateTo = '';
            },
        }"
        class="space-y-6"
    >
        <x-ui.section-heading eyebrow="Compliance" title="Audit Log">
            <x-slot:actions>
                <span class="inline-flex items-center gap-1.5 rounded-xl border border-theme-strong bg-gold-soft px-3 py-1.5 text-xs font-medium text-gold-accent">
                    <x-ui.icon name="lock" class="h-3.5 w-3.5" />
                    <span>Read-Only Ledger</span>
                </span>
            </x-slot:actions>
        </x-ui.section-heading>

        {{-- Unified Filter + Table Card --}}
        <x-ui.card title="Events">
            <x-slot:actions>
                <button type="button" x-on:click="resetFilters()" class="sig-btn-ghost rounded-xl px-3 py-1.5 text-xs font-medium cursor-pointer">
                    Reset
                </button>
            </x-slot:actions>

            {{-- Row 1: Search (left) + Date (right) --}}
            <div class="mb-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="relative sm:w-1/2 lg:w-2/5">
                    <x-ui.icon name="search" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-theme-muted" />
                    <input
                        type="search"
                        x-model="search"
                        placeholder="Search user, event, subject…"
                        class="sig-input w-full rounded-xl py-2 pl-9 pr-3 text-xs"
                    >
                </div>
                <div class="text-xs font-medium text-theme-muted">
                    {{ now('Asia/Manila')->format('F j, Y') }}
                </div>
            </div>

            {{-- Row 2: Branches, Actions, Date range --}}
            <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <select x-model="branchFilter" class="sig-input rounded-xl px-3 py-2 text-xs">
                    <option value="all">All Branches</option>
                    <option value="hq">HQ Global</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch['id'] }}">{{ $branch['code'] }} · {{ $branch['name'] }}</option>
                    @endforeach
                </select>

                <select x-model="actionFilter" class="sig-input rounded-xl px-3 py-2 text-xs">
                    <option value="all">All Events</option>
                    @foreach ($actions as $actionOption)
                        <option value="{{ $actionOption['value'] }}">{{ $actionOption['label'] }}</option>
                    @endforeach
                </select>

                <div class="flex items-center gap-2">
                    <input type="date" x-model="dateFrom" class="sig-input w-full rounded-xl px-2.5 py-2 text-xs tabular-nums" aria-label="From date">
                    <input type="date" x-model="dateTo" class="sig-input w-full rounded-xl px-2.5 py-2 text-xs tabular-nums" aria-label="To date">
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-theme">
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Time (PHT)</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Branch</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">User</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Event</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Subject & Summary</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">IP</th>
                            <th class="pb-3 text-right text-xs font-medium text-theme-muted">Details</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-theme">
                        <template x-for="entry in filtered" :key="entry.id">
                            <tr class="hover:bg-theme-elevated/45 transition">
                                <td class="py-3.5 pr-3 font-mono text-xs tabular-nums text-theme-muted whitespace-nowrap" x-text="entry.timestamp"></td>
                                <td class="py-3.5 pr-3">
                                    <span class="rounded-md bg-gold-soft px-2 py-0.5 font-mono text-xs font-semibold text-gold-accent" x-text="entry.branch_code"></span>
                                </td>
                                <td class="py-3.5 pr-3 font-medium text-theme-primary whitespace-nowrap" x-text="entry.user_name"></td>
                                <td class="py-3.5 pr-3">
                                    <span
                                        class="inline-flex items-center rounded-lg border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap"
                                        :class="actionBadgeClass(entry.tone)"
                                        x-text="entry.action_label"
                                    ></span>
                                </td>
                                <td class="py-3.5 pr-3">
                                    <p class="text-xs font-medium text-theme-primary" x-text="entry.subject"></p>
                                    <p class="text-xs text-theme-muted truncate max-w-xs" x-text="entry.summary"></p>
                                </td>
                                <td class="py-3.5 pr-3 font-mono text-xs text-theme-muted whitespace-nowrap" x-text="entry.ip_address"></td>
                                <td class="py-3.5 text-right whitespace-nowrap">
                                    <button
                                        type="button"
                                        x-on:click="inspect(entry)"
                                        class="text-xs font-medium text-gold-accent hover:underline cursor-pointer"
                                    >
                                        Inspect
                                    </button>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="filtered.length === 0" x-cloak>
                            <td colspan="7" class="py-8 text-center text-xs text-theme-muted">
                                No matching events found.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-ui.card>

        <x-ui.modal name="audit-inspector" title="Change Details" maxWidth="max-w-2xl">
            <div x-show="selectedEntry" class="space-y-4">
                <div class="sig-elevated rounded-xl px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div>
                        <span class="font-semibold text-gold-accent" x-text="selectedEntry?.action_label"></span>
                        <span class="mx-2 text-theme-muted">·</span>
                        <span class="text-theme-primary font-medium" x-text="selectedEntry?.subject"></span>
                        <span class="mx-2 text-theme-muted">·</span>
                        <span class="text-theme-secondary" x-text="selectedEntry?.user_name"></span>
                    </div>
                    <span class="font-mono text-theme-muted tabular-nums" x-text="selectedEntry?.timestamp + ' PHT'"></span>
                </div>

                <div class="overflow-x-auto rounded-xl border border-theme">
                    <table class="w-full text-xs">
                        <thead class="bg-theme-elevated/60 border-b border-theme">
                            <tr>
                                <th class="px-3.5 py-2.5 text-left font-medium text-theme-muted">Field</th>
                                <th class="px-3.5 py-2.5 text-left font-medium text-rose-600 dark:text-rose-400">Before</th>
                                <th class="px-3.5 py-2.5 text-left font-medium text-emerald-600 dark:text-emerald-400">After</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-theme">
                            <template x-for="diff in (selectedEntry?.diffs || [])" :key="diff.field">
                                <tr>
                                    <td class="px-3.5 py-2.5 font-medium text-theme-primary" x-text="diff.field"></td>
                                    <td class="px-3.5 py-2.5 text-theme-secondary" x-text="diff.before"></td>
                                    <td class="px-3.5 py-2.5 font-medium text-theme-primary" x-text="diff.after"></td>
                                </tr>
                            </template>
                            <tr x-show="(selectedEntry?.diffs || []).length === 0">
                                <td colspan="3" class="px-3.5 py-6 text-center text-theme-muted">
                                    No field-level changes recorded for this event.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end border-t border-theme pt-4">
                    <button type="button" x-on:click="$dispatch('close-modal', 'audit-inspector')" class="sig-btn-gold rounded-xl px-4 py-2 text-xs cursor-pointer">
                        Close
                    </button>
                </div>
            </div>
        </x-ui.modal>
    </div>
</x-layouts.app>
