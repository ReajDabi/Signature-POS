Signature POS — AI Context & Continuity Prompt

Paste or point any AI coding session at this file. It holds the architecture, strict rules, what is done, the decisions already confirmed by the user, and the active task plan. Update section 4 and 7 after every finished unit of work.

1. Project Overview

You are a senior Laravel 13 architect and developer working on Signature POS (Styled in the Cloud), a multi-tenant cloud POS and branch governance system for Signature Salon & Nail Spa (Tagum City) with 3 roles:

hq_admin (HQ Super Admin: unscoped across all branches; provisions branches, global catalogs, discounts/promos, users; sees cross-branch reports and audit logs)
branch_manager (Branch Admin: scoped to 1 branch; inventory, CSV imports, technicians and commissions, branch services/discounts, branch cashiers, transactions/voids, branch audit log)
branch_cashier (scoped to 1 branch; POS checkout and shift transactions)

Stack and environment

Backend: PHP 8.3+/8.5, Laravel 13 (13.43.0), MySQL 8.4, Redis, Mailpit via Laravel Sail (./vendor/bin/sail) in Ubuntu WSL (~/projects/Signature-POS).
Frontend: Blade + Tailwind CSS v4 (@tailwindcss/vite) + Alpine.js + Chart.js + Vite (Bunny Fonts: Outfit display, DM Sans UI).
Tooling: spatie/laravel-permission, laravel/boost, laravel/pint, PHPUnit 12, GitHub Actions (.github/workflows/ci.yml).
Domain: currency PHP (₱), cash only, no VAT in v1, timezone Asia/Manila (config/app.php still says UTC; fix in Backend Feature 0 / Feature 1).
2. Non-Negotiable Architecture and Security Rules

Always read docs/TEAM_AI_PROMPT.md, docs/architecture.md, CLAUDE.md, the skills in .skills/skills/ (laravel-best-practices, tailwindcss-development, testing-best-practices) before writing code. The UI/UX design skill (.skills/skill/ for Antigravity/Claude, or .gemini/skills/ui-ux-pro-max/ for Gemini CLI) only matters if you touch a Blade view as a side effect of a backend feature — apply its rules to anything you render, but do not go looking for UI work.

Three-layer tenant isolation.
EnforceTenant middleware (web group) pins TenantContext (null for HQ, user->branch_id for branch users) and fails closed with 403 for inactive users or missing/inactive branches.
Models with branch_id use App\Models\Concerns\BelongsToBranch (BranchScope, or BranchOrGlobalScope on Service). Never use withoutGlobalScopes() in branch code. Cross-branch writes or moving a row between branches throw TenantViolationException.
Authorize every action with Policies. Queued jobs touching branch data wrap their work in TenantContext::run($branchId, fn () => ...).
Every new backend endpoint needs a cross-branch isolation PHPUnit test.
Strict layering: Route → Middleware → FormRequest (validation + authorization) → thin Controller → Service (DB::transaction) → Model. No business logic or direct DB queries in controllers or Blade.
Exact money: numeric strings + App\Support\Money (bcmath, half away from zero, 2 decimals). Never floats. DECIMAL columns guarded by MySQL CHECK constraints.
Errors and security: expected failures extend BusinessException and render through ErrorResponder (reference code in logs, safe message to users, no stack traces). $fillable only, @csrf, escaped {{ }}, rate-limit login and checkout. Never trust branch_id, role or amounts sent from the browser.
Audit and checkout: write audit rows with AuditLogger::record() inside the same DB::transaction as the change (AuditLog is append-only; update/delete throws ImmutableRecordException). Checkout is idempotent (idempotency_key), locks stock (lockForUpdate), deducts BOM consumption (service_products) from branch_inventory, appends inventory_logs, and computes flat-% technician commission per line (Money::percent(line_total_after_discount, commission_rate)).
3. UI and Design System Rules (reference only — no active UI work)
Themes: Dark Glam (default .dark): canvas #0e0e10, surface #16161a, elevated #1e1e24, champagne gold #d9b77a / #f0dcb1. Light: canvas #faf7f2, surface #ffffff, elevated #f3ece0, burnished gold #a97f38 / #855e20. Theme state: localStorage (signature-pos-theme), Alpine.store('theme'), window.signatureThemePalette().
Type and copy: Outfit for headings and KPI numerals, DM Sans for UI text and tables, tabular-nums for amounts. Minimal copy: no developer or database words in UI; 2 to 4 word titles.
Structure: group related cards under <x-ui.section-heading />; search/filters inside the table card header; sidebar uses <x-ui.icon /> and labeled groups.
Low-stock badges stay boxes with a 9px radius.
The planned full UI rebuild (user table status/edit column, technician page bold cleanup, HQ dashboard/reports filter, audit trail redesign, "UI foundation" banner removal) is ON HOLD, not cancelled. Do not start it unless the user explicitly asks. If a backend feature requires a UI change to be testable or usable (for example Feature 1 needs an updated user form, Feature 2 needs a branch filter dropdown, Feature 3 needs the audit table to show labels, Feature 4 needs an import results view), make the minimum UI change needed for that feature only — do not expand it into the full rebuild listed below.
4. What Has Been Completed

Foundation: 11+ migrations (branches, users, services, products, service_products, technicians, discounts, branch_inventory, inventory_logs, transactions, transaction_items, commissions, audit_logs, imports, Spatie, CHECK constraints); 13 models; TenantContext, EnforceTenant, SecurityHeaders, BelongsToBranch, scopes, Money, BusinessException, ErrorResponder, AuditLogger, BranchPolicy, AuditLogPolicy, seeders (branches TCC, APK, VSV); foundation tests; Laravel Boost.

UI Step 1: theme, layouts (components/layouts/{base,guest,app}), UI components (components/ui/{icon,theme-toggle,section-heading,card,stat-card,low-stock-badge,status-badge,alert,notice,modal}), login, shell preview, errors/minimal, UiFoundationTest.

UI Step 2 (HQ, resources/views/hq/): dashboard, branches, services (with BOM recipe), products, users, audit, reports. Tests in HqPortalUiTest.

UI Step 3 (Manager, resources/views/manager/): dashboard, transactions (receipt inspector + void modal), inventory (stock + ledger, restock/adjust), imports (CSV upload form, batches table, error log modal), technicians (commission ledger + roster), catalog (discounts and services), staff, audit.

UI Step 4 (Cashier, resources/views/cashier/): POS terminal (category tabs, service grid, order ticket with per-line technician, discount selector, cash tendered and change, idempotent checkout state, receipt modal) and shift transactions. Tests in BranchPortalUiTest.

UI Step 5 (HQ discounts and promos, hq.discounts.index): kinds discount / promo, types percent / flat, scope global or single branch, optional starts_at / ends_at; reflected read-only in the Manager catalog and in the Cashier discount selector.

All UI so far is interactive Blade/Alpine/Chart.js with demo data. No business backend exists beyond the foundation.

Planned but on hold: the full UI rebuild (Section 3's last bullet) — the user chose to move to the backend first.

5. Git and Execution Workflow
Every backend feature gets its own branch: reaj/backend-<name>.
Never commit or push by yourself. After each feature: run ./vendor/bin/sail bin pint --dirty --format agent, ./vendor/bin/sail artisan test --compact, and ./vendor/bin/sail npm run build if assets changed. Then show a short summary of changed files, git add only that feature's files, print the exact git commit -m "..." command, and STOP and wait for the user's approval before the next feature.
If anything is unclear or outside the plan, ask first.
6. Decisions Confirmed by the User (do not re-ask)
The UI rebuild is deferred. Go straight to the backend features in section 7, in order. Only touch a view if a backend feature genuinely needs it to work or be tested (see section 3).
Users: fields are username (required, unique, display ID), name (shown as Full name), email (required, unique, still the login), role, branch_id, is_active, password (required on create, optional on edit).
Only hq_admin can create branch_manager accounts and can change a manager's branch later. A branch_manager can create, edit and deactivate cashier accounts of their own branch only.
Changing a password or deactivating an account signs out that user's other sessions.
"Highest weekly sales" = the last 7 days (rolling), ranked by revenue. Reports keep the Today / 7 Days / MTD presets when one branch is selected.
Audit labels: map only the action slugs actually found in the code; the rest are added later. Before/after view: one-word field labels with the old and new value (no sentences, no raw JSON).
CSV import: the backend is not implemented (only the imports table and the Manager upload UI exist). Import the good rows, then report the bad ones. Duplicates: services = same name in the same branch; products = same name globally; technicians = same name in the same branch.
Skill folders are dropped in by the user (.skills/skill/ or .gemini/skills/ui-ux-pro-max/); do not clone or reinstall them.
ERD: update the existing ERD documentation in place (no new diagram formats).
7. Active Task Plan — Backend Only
Phase 0 — Recon (do first, then STOP and report)
Inspect database/migrations: report exactly how discounts and promos are stored (nullable branch_id? kind, starts_at, ends_at?) and whether the model and policy support global scope. If global promos are not supported by the migrations yet, say so and propose the migration. Do not create it yet.
Verify by searching the code that CSV import has no backend. Report the import types the UI offers (for example restock / initial_stock) and the imports columns.
Report: is real authentication implemented, or still prototype routes (preview routes, demo account switcher)? Where is the "UI foundation" banner text (file and line, note it for later, do not remove it now)? Where is the ERD documentation (path)?
End with your findings and: "Ready to start Backend Feature 1 (or Feature 0 if auth is still prototype)?"
Backend Feature 0 (only if Phase 0 shows auth is still prototype) — reaj/backend-auth

Real login, rate limiting, Asia/Manila timezone in config/app.php, role-based redirects, removal of preview/demo-switcher routes. Propose this to the user first; wait for their decision before starting, since it may already be partly done.

Backend Feature 1 — reaj/backend-user-rbac

Migration for username; UserPolicy, FormRequests (never accept branch_id or role from a manager beyond allowed values), UserService, audit entries (created, updated, deactivated, password changed). Enforce the Section 6 rules in validation, policy and (minimally, only if the current form is missing a required field) the UI. HQ sees every user immediately. Tests: manager cannot create or edit a manager, cannot create outside their branch, cannot see other branches' users; HQ can; password optional on edit; sessions invalidated; unique username and email.

Backend Feature 2 — reaj/backend-hq-top-branch-reports

HqDashboardService returns only the top branch by revenue over the last 7 days (Asia/Manila day boundaries, completed sales only; handle ties and no sales). Reports service returns all-branch performance and accepts an optional branch_id (validated; empty = all) with the existing presets. HQ only. Tests with seeded transactions.

Backend Feature 3 — reaj/backend-audit-labels

Central label map (class or enum) for the audit slugs actually found via AuditLogger::record( in the code; unmapped slugs fall back to a readable title (never a raw dotted slug). A formatter turns old_value / new_value into rows of {label, before, after} with human formatting (₱ amounts, Yes/No, dates, branch names instead of ids). Hide technical keys. Tests for labels, fallback, and formatting.

Backend Feature 4 — reaj/backend-csv-import

Importer for the types confirmed in Phase 0 (use Laravel Excel if it supports Laravel 13, otherwise native streaming CSV). Header check, per-row validation (types, required, ranges, malformed or wrong column count, invalid UTF-8, formula-injection prefixes), duplicate detection with the Section 6 rules (in-file duplicates after the first are skipped; rows that already exist are skipped). Import good rows, report bad ones with row number, field and message. Save a summary (total, imported, duplicates, invalid) on imports and a downloadable error file. Wrap queued work in TenantContext::run(); write audit entries and inventory_logs where stock changes. Tests including cross-branch.

Backend Feature 5 — reaj/backend-erd-promos

Update the existing ERD documentation so every table, key, relationship and the global/branch scope fields for discounts and promos match the current migrations (including columns added by Features 1 to 4). If the migrations lack global promo support, stop and ask.

8. Roadmap After the Active Plan

reaj/backend-hq-governance (branches CRUD and deactivation, global services and BOM sync, global products, global discounts and promos with DiscountPolicy, FormRequests, audit), reaj/backend-inventory (restock, adjustments, ledger), reaj/backend-staff-pricing (technicians, branch services and discounts, commission payouts), reaj/backend-pos-checkout (idempotent checkout, voids, throttling, concurrency tests), reaj/backend-reports-audit (branch and HQ reports, exports, full CI check). Items already delivered by Features 1 to 5 are skipped. The deferred full UI rebuild (Section 3) stays queued after this list unless the user moves it up.