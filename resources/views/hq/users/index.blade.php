<x-layouts.app title="Users & Roles" portal="hq">
    @php
        $userRows = $users->map(fn (\App\Models\User $u): array => [
            'id' => $u->id,
            'username' => $u->username,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->roleEnum()?->value ?? 'branch_cashier',
            'branch_id' => $u->branch_id,
            'branch_code' => $u->branch?->code ?? 'HQ',
            'branch_name' => $u->branch?->name ?? 'HQ Global',
            'is_active' => (bool) $u->is_active,
            'is_self' => $u->id === $currentUserId,
        ])->values();

        $branchOptions = $branches->map(fn (\App\Models\Branch $b): array => [
            'id' => $b->id,
            'code' => $b->code,
            'name' => $b->name,
        ])->values();

        $defaultBranchId = $branchOptions->first()['id'] ?? '';
    @endphp

    <div
        x-data="{
            users: @js($userRows),
            branches: @js($branchOptions),
            defaultBranchId: @js($defaultBranchId),
            search: '',
            roleFilter: 'all',
            branchFilter: 'all',
            editingId: @js(old('_editing_id')),
            form: {
                username: @js(old('username', '')),
                name: @js(old('name', '')),
                email: @js(old('email', '')),
                role: @js(old('role', 'branch_cashier')),
                branch_id: @js(old('branch_id', $defaultBranchId)),
                password: '',
                is_active: @js($errors->any() ? (bool) old('is_active') : true),
            },
            roleLabel(role) {
                return { hq_admin: 'HQ Super Admin', branch_manager: 'Branch Manager', branch_cashier: 'Branch Cashier' }[role] || role;
            },
            initials(name) {
                return name.split(' ').filter(Boolean).slice(0, 2).map((p) => p[0].toUpperCase()).join('');
            },
            get filtered() {
                const q = this.search.trim().toLowerCase();
                return this.users.filter((u) => {
                    const matchQ = !q || u.name.toLowerCase().includes(q) || u.username.toLowerCase().includes(q) || u.email.toLowerCase().includes(q);
                    const matchRole = this.roleFilter === 'all' || u.role === this.roleFilter;
                    const matchBranch = this.branchFilter === 'all' || u.branch_code === this.branchFilter;
                    return matchQ && matchRole && matchBranch;
                });
            },
            openCreate() {
                this.editingId = null;
                this.form = { username: '', name: '', email: '', role: 'branch_cashier', branch_id: this.defaultBranchId, password: '', is_active: true };
                $dispatch('open-modal', 'user-editor');
            },
            openEdit(user) {
                this.editingId = user.id;
                this.form = {
                    username: user.username,
                    name: user.name,
                    email: user.email,
                    role: user.role,
                    branch_id: user.branch_id ?? this.defaultBranchId,
                    password: '',
                    is_active: user.is_active,
                };
                $dispatch('open-modal', 'user-editor');
            },
        }"
        @if ($errors->any())
            x-init="$nextTick(() => $dispatch('open-modal', 'user-editor'))"
        @endif
        class="space-y-6"
    >
        <x-ui.section-heading eyebrow="Access Control" title="Team & Roles">
            <x-slot:actions>
                <button
                    type="button"
                    x-on:click="openCreate()"
                    class="sig-btn-gold inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-xs cursor-pointer"
                >
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    <span>Add User</span>
                </button>
            </x-slot:actions>
        </x-ui.section-heading>

        @if ($errors->any())
            <div class="rounded-2xl border border-rose-500/35 bg-rose-500/10 px-4 py-3 text-xs text-rose-700 dark:text-rose-300">
                <ul class="list-disc pl-4 space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <x-ui.card>
            <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative">
                        <x-ui.icon name="search" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-theme-muted" />
                        <input
                            type="search"
                            x-model="search"
                            placeholder="Search users…"
                            class="sig-input rounded-xl py-2 pl-9 pr-3 text-xs w-52"
                        >
                    </div>
                    <select x-model="roleFilter" class="sig-input rounded-xl px-3 py-2 text-xs">
                        <option value="all">All Roles</option>
                        <option value="hq_admin">HQ Super Admin</option>
                        <option value="branch_manager">Branch Manager</option>
                        <option value="branch_cashier">Branch Cashier</option>
                    </select>
                    <select x-model="branchFilter" class="sig-input rounded-xl px-3 py-2 text-xs">
                        <option value="all">All Branches</option>
                        <option value="HQ">HQ Global</option>
                        <template x-for="branch in branches" :key="branch.id">
                            <option :value="branch.code" x-text="branch.code"></option>
                        </template>
                    </select>
                </div>
                <span class="text-xs text-theme-muted tabular-nums" x-text="filtered.length + ' accounts'"></span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-theme">
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">User</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Email</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Role</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Branch</th>
                            <th class="pb-3 text-left text-xs font-medium text-theme-muted">Status</th>
                            <th class="pb-3 text-right text-xs font-medium text-theme-muted">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-theme">
                        <template x-for="user in filtered" :key="user.id">
                            <tr class="hover:bg-theme-elevated/45 transition">
                                <td class="py-3.5 pr-4">
                                    <div class="flex items-center gap-3">
                                        <span
                                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-theme-strong bg-gold-soft text-xs font-semibold text-gold-accent"
                                            x-text="initials(user.name)"
                                        ></span>
                                        <div>
                                            <p class="font-medium text-theme-primary" x-text="user.name"></p>
                                            <p class="font-mono text-xs text-theme-muted" x-text="'@' + user.username"></p>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 pr-4 font-mono text-xs text-theme-muted" x-text="user.email"></td>
                                <td class="py-3.5 pr-4">
                                    <span
                                        class="inline-flex items-center rounded-lg border px-2.5 py-0.5 text-xs font-medium"
                                        :class="{
                                            'border-gold-500/35 bg-gold-soft text-gold-accent': user.role === 'hq_admin',
                                            'border-sky-500/35 bg-sky-500/10 text-sky-700 dark:text-sky-300': user.role === 'branch_manager',
                                            'border-theme-strong bg-theme-elevated text-theme-secondary': user.role === 'branch_cashier',
                                        }"
                                        x-text="roleLabel(user.role)"
                                    ></span>
                                </td>
                                <td class="py-3.5 pr-4">
                                    <span class="rounded-md bg-gold-soft px-2 py-0.5 font-mono text-xs font-semibold text-gold-accent" x-text="user.branch_code"></span>
                                </td>
                                <td class="py-3.5 pr-4">
                                    <span
                                        class="inline-flex items-center rounded-lg border px-2.5 py-0.5 text-xs font-medium"
                                        :class="user.is_active
                                            ? 'border-emerald-500/35 bg-emerald-500/12 text-emerald-700 dark:text-emerald-300'
                                            : 'border-rose-500/35 bg-rose-500/12 text-rose-700 dark:text-rose-300'"
                                        x-text="user.is_active ? 'Active' : 'Inactive'"
                                    ></span>
                                </td>
                                <td class="py-3.5 text-right">
                                    <button
                                        type="button"
                                        x-on:click="openEdit(user)"
                                        class="text-xs font-medium text-gold-accent hover:underline cursor-pointer"
                                    >
                                        Edit
                                    </button>
                                </td>
                            </tr>
                        </template>
                        <tr x-show="filtered.length === 0" x-cloak>
                            <td colspan="6" class="py-8 text-center text-xs text-theme-muted">
                                No matching users found.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-ui.card>

        <x-ui.modal name="user-editor" title="User Account" maxWidth="max-w-xl">
            <form
                method="POST"
                :action="editingId ? '{{ url('/hq/users') }}/' + editingId : '{{ route('hq.users.store') }}'"
                class="space-y-4"
            >
                @csrf
                <template x-if="editingId">
                    <input type="hidden" name="_method" value="PUT">
                </template>
                <input type="hidden" name="_editing_id" :value="editingId ?? ''">

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1.5 block text-xs font-medium text-theme-secondary">Username</label>
                        <input type="text" name="username" x-model="form.username" required class="sig-input w-full rounded-xl px-3.5 py-2.5 text-sm" placeholder="username">
                    </div>
                    <div>
                        <label class="mb-1.5 block text-xs font-medium text-theme-secondary">Full Name</label>
                        <input type="text" name="name" x-model="form.name" required class="sig-input w-full rounded-xl px-3.5 py-2.5 text-sm" placeholder="Full Name">
                    </div>
                    <div>
                        <label class="mb-1.5 block text-xs font-medium text-theme-secondary">Email</label>
                        <input type="email" name="email" x-model="form.email" required class="sig-input w-full rounded-xl px-3.5 py-2.5 text-sm" placeholder="user@signature.test">
                    </div>
                    <div>
                        <label class="mb-1.5 block text-xs font-medium text-theme-secondary">Role</label>
                        <select name="role" x-model="form.role" class="sig-input w-full rounded-xl px-3.5 py-2.5 text-sm">
                            <option value="hq_admin">HQ Super Admin</option>
                            <option value="branch_manager">Branch Manager</option>
                            <option value="branch_cashier">Branch Cashier</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1.5 block text-xs font-medium text-theme-secondary">Branch</label>
                        <select
                            name="branch_id"
                            x-model="form.branch_id"
                            :disabled="form.role === 'hq_admin'"
                            class="sig-input w-full rounded-xl px-3.5 py-2.5 text-sm disabled:opacity-55"
                        >
                            <template x-for="branch in branches" :key="branch.id">
                                <option :value="branch.id" x-text="branch.name + ' (' + branch.code + ')'"></option>
                            </template>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-theme-secondary" x-text="editingId ? 'New Password (Optional)' : 'Password'"></label>
                    <input type="password" name="password" x-model="form.password" :required="!editingId" class="sig-input w-full rounded-xl px-3.5 py-2.5 text-sm" placeholder="Min. 8 characters">
                </div>
                <label class="inline-flex items-center gap-2.5 text-xs text-theme-secondary cursor-pointer select-none">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" x-model="form.is_active" class="h-4 w-4 rounded border-theme accent-[#d9b77a]">
                    <span>Active</span>
                </label>

                <div class="flex justify-end gap-2 border-t border-theme pt-4">
                    <button type="button" x-on:click="$dispatch('close-modal', 'user-editor')" class="sig-btn-ghost rounded-xl px-4 py-2 text-xs font-medium cursor-pointer">
                        Cancel
                    </button>
                    <button type="submit" class="sig-btn-gold rounded-xl px-4 py-2 text-xs cursor-pointer">
                        <span x-text="editingId ? 'Save Changes' : 'Create User'"></span>
                    </button>
                </div>
            </form>
        </x-ui.modal>
    </div>
</x-layouts.app>
