<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hq\StoreHqDiscountRequest;
use App\Http\Requests\Hq\UpdateHqDiscountRequest;
use App\Models\Branch;
use App\Models\Discount;
use App\Services\DiscountService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DiscountController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $discounts = Discount::query()
            ->with('branch:id,code,name')
            ->orderByRaw('branch_id IS NOT NULL')
            ->orderByDesc('is_active')
            ->orderBy('label')
            ->get();

        $branches = Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $initialDiscounts = $discounts->isNotEmpty()
            ? $discounts->map(fn (Discount $discount): array => $this->mapDiscount($discount))->values()->all()
            : $this->fallbackDiscounts();

        $branchOptions = $branches->isNotEmpty()
            ? $branches->map(static fn (Branch $branch): array => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
            ])->values()->all()
            : [
                ['id' => 1, 'code' => 'TCC', 'name' => 'Tagum City Center'],
                ['id' => 2, 'code' => 'APK', 'name' => 'Apokon'],
                ['id' => 3, 'code' => 'VSV', 'name' => 'Visayan Village'],
            ];

        return view('hq.discounts.index', [
            'initialDiscounts' => $initialDiscounts,
            'branchOptions' => $branchOptions,
        ]);
    }

    public function store(StoreHqDiscountRequest $request, DiscountService $discountService): RedirectResponse
    {
        $created = $discountService->create($request->validated());
        $suffix = $created->isGlobal() ? ' across all branches' : '';

        return redirect()
            ->route('hq.discounts.index')
            ->with('status', "{$created->label} published{$suffix}.");
    }

    public function update(UpdateHqDiscountRequest $request, Discount $discount, DiscountService $discountService): RedirectResponse
    {
        $updated = $discountService->update($discount, $request->validated());
        $suffix = $updated->isGlobal() ? ' across all branches' : '';

        return redirect()
            ->route('hq.discounts.index')
            ->with('status', "{$updated->label} updated{$suffix}.");
    }

    public function toggle(Request $request, Discount $discount, DiscountService $discountService): RedirectResponse
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $updated = $discountService->toggleActive($discount);
        $state = $updated->is_active ? 'activated' : 'paused';

        return redirect()
            ->route('hq.discounts.index')
            ->with('status', "{$updated->label} {$state}.");
    }

    /**
     * @return array<string, mixed>
     */
    private function mapDiscount(Discount $discount): array
    {
        return [
            'id' => $discount->id,
            'label' => $discount->label,
            'kind' => $discount->kind->value,
            'type' => $discount->type->value,
            'value' => Money::round((string) $discount->value),
            'scope' => $discount->branch_id === null ? 'global' : 'branch',
            'branch_id' => $discount->branch_id,
            'branch_code' => $discount->branch?->code ?? 'Global',
            'starts_at' => $discount->starts_at?->toDateString() ?? '',
            'ends_at' => $discount->ends_at?->toDateString() ?? '',
            'is_active' => (bool) $discount->is_active,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fallbackDiscounts(): array
    {
        return [
            [
                'id' => 1,
                'label' => 'Senior citizen 20%',
                'kind' => 'discount',
                'type' => 'percent',
                'value' => '20.00',
                'scope' => 'global',
                'branch_id' => null,
                'branch_code' => 'Global',
                'starts_at' => '',
                'ends_at' => '',
                'is_active' => true,
            ],
            [
                'id' => 2,
                'label' => 'Holiday Glam 15% Off',
                'kind' => 'promo',
                'type' => 'percent',
                'value' => '15.00',
                'scope' => 'global',
                'branch_id' => null,
                'branch_code' => 'Global',
                'starts_at' => '2026-11-25',
                'ends_at' => '2026-12-31',
                'is_active' => true,
            ],
        ];
    }
}
