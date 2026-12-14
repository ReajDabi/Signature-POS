<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\StoreBranchDiscountRequest;
use App\Http\Requests\Manager\StoreBranchServiceRequest;
use App\Http\Requests\Manager\UpdateBranchDiscountRequest;
use App\Http\Requests\Manager\UpdateBranchServiceRequest;
use App\Models\Discount;
use App\Models\Service;
use App\Services\DiscountService;
use App\Services\ServiceCatalogService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CatalogController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null, 403);

        $branch = $user->branch;
        $branchLabel = $branch !== null
            ? "{$branch->name} · {$branch->code}"
            : 'Branch Scope';
        $branchCode = $branch?->code ?? 'Branch';

        $discounts = Discount::query()
            ->orderByRaw('branch_id IS NOT NULL')
            ->orderByDesc('is_active')
            ->orderBy('label')
            ->get();

        $services = Service::query()
            ->orderByRaw('branch_id IS NOT NULL')
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        $initialDiscounts = $discounts->isNotEmpty()
            ? $discounts->map(fn (Discount $d): array => $this->mapDiscount($d))->values()->all()
            : $this->fallbackDiscounts();

        $initialServices = $services->isNotEmpty()
            ? $services->map(fn (Service $s): array => $this->mapService($s))->values()->all()
            : $this->fallbackServices();

        return view('manager.catalog.index', [
            'branchLabel' => $branchLabel,
            'branchCode' => $branchCode,
            'initialDiscounts' => $initialDiscounts,
            'initialServices' => $initialServices,
        ]);
    }

    public function storeDiscount(StoreBranchDiscountRequest $request, DiscountService $discountService): RedirectResponse
    {
        $created = $discountService->create([
            ...$request->validated(),
            'scope' => 'branch',
            'branch_id' => $request->user()->branch_id,
        ]);

        return redirect()
            ->route('manager.catalog.index')
            ->with('status', "{$created->label} added.");
    }

    public function updateDiscount(
        UpdateBranchDiscountRequest $request,
        Discount $discount,
        DiscountService $discountService,
    ): RedirectResponse {
        $updated = $discountService->update($discount, [
            ...$request->validated(),
            'scope' => 'branch',
            'branch_id' => $request->user()->branch_id,
        ]);

        return redirect()
            ->route('manager.catalog.index')
            ->with('status', "{$updated->label} updated.");
    }

    public function toggleDiscount(
        Request $request,
        Discount $discount,
        DiscountService $discountService,
    ): RedirectResponse {
        $user = $request->user();
        abort_if(
            $user === null
            || $user->branch_id === null
            || $discount->branch_id === null
            || (int) $discount->branch_id !== (int) $user->branch_id,
            403,
        );

        $updated = $discountService->toggleActive($discount);
        $state = $updated->is_active ? 'activated' : 'paused';

        return redirect()
            ->route('manager.catalog.index')
            ->with('status', "{$updated->label} {$state}.");
    }

    public function storeService(StoreBranchServiceRequest $request, ServiceCatalogService $catalogService): RedirectResponse
    {
        $created = $catalogService->create([
            ...$request->validated(),
            'scope' => 'branch',
            'branch_id' => $request->user()->branch_id,
        ]);

        return redirect()
            ->route('manager.catalog.index')
            ->with('status', "{$created->name} added to branch menu.");
    }

    public function updateService(
        UpdateBranchServiceRequest $request,
        Service $service,
        ServiceCatalogService $catalogService,
    ): RedirectResponse {
        $updated = $catalogService->update($service, [
            ...$request->validated(),
            'scope' => 'branch',
            'branch_id' => $request->user()->branch_id,
        ]);

        return redirect()
            ->route('manager.catalog.index')
            ->with('status', "{$updated->name} updated.");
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
            'starts_at' => $discount->starts_at?->toDateString() ?? '',
            'ends_at' => $discount->ends_at?->toDateString() ?? '',
            'schedule' => $this->formatSchedule($discount),
            'is_active' => (bool) $discount->is_active,
        ];
    }

    private function formatSchedule(Discount $discount): string
    {
        $start = $discount->starts_at?->toDateString();
        $end = $discount->ends_at?->toDateString();

        if ($start === null && $end === null) {
            return 'Always valid';
        }

        if ($start !== null && $end !== null) {
            return "{$start} → {$end}";
        }

        return $start !== null ? "From {$start}" : "Until {$end}";
    }

    /**
     * @return array<string, mixed>
     */
    private function mapService(Service $service): array
    {
        return [
            'id' => $service->id,
            'name' => $service->name,
            'category' => $service->category,
            'price' => Money::round((string) $service->price),
            'duration_min' => (int) $service->duration_min,
            'scope' => $service->branch_id === null ? 'global' : 'branch',
            'is_active' => (bool) $service->is_active,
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
                'starts_at' => '',
                'ends_at' => '',
                'schedule' => 'Always valid',
                'is_active' => true,
            ],
            [
                'id' => 2,
                'label' => 'Holiday Glam 15% Off',
                'kind' => 'promo',
                'type' => 'percent',
                'value' => '15.00',
                'scope' => 'global',
                'starts_at' => '2026-11-25',
                'ends_at' => '2026-12-31',
                'schedule' => '2026-11-25 → 2026-12-31',
                'is_active' => true,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fallbackServices(): array
    {
        return [
            [
                'id' => 1,
                'name' => 'Haircut (Women)',
                'category' => 'Hair',
                'price' => '350.00',
                'duration_min' => 45,
                'scope' => 'global',
                'is_active' => true,
            ],
            [
                'id' => 2,
                'name' => 'Hair Color (Full)',
                'category' => 'Hair',
                'price' => '1800.00',
                'duration_min' => 120,
                'scope' => 'global',
                'is_active' => true,
            ],
        ];
    }
}
