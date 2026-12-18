<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hq\StoreHqServiceRequest;
use App\Http\Requests\Hq\SyncServiceBomRequest;
use App\Http\Requests\Hq\UpdateHqServiceRequest;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Service;
use App\Services\ServiceCatalogService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ServiceController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $services = Service::query()
            ->with(['branch:id,code,name', 'products:id,name,unit'])
            ->orderByRaw('branch_id IS NOT NULL')
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        $branches = Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit']);

        $initialServices = $services
            ->map(fn (Service $service): array => $this->mapService($service))
            ->values()
            ->all();

        $productOptions = $products->map(static fn (Product $product): array => [
            'id' => $product->id,
            'name' => $product->name,
            'unit' => $product->unit,
        ])->values()->all();

        $branchOptions = $branches->map(static fn (Branch $branch): array => [
            'id' => $branch->id,
            'code' => $branch->code,
            'name' => $branch->name,
        ])->values()->all();

        return view('hq.services.index', [
            'initialServices' => $initialServices,
            'productOptions' => $productOptions,
            'branchOptions' => $branchOptions,
        ]);
    }

    public function store(StoreHqServiceRequest $request, ServiceCatalogService $catalogService): RedirectResponse
    {
        $service = $catalogService->create($request->validated());

        return redirect()
            ->route('hq.services.index')
            ->with('status', "{$service->name} added.");
    }

    public function update(UpdateHqServiceRequest $request, Service $service, ServiceCatalogService $catalogService): RedirectResponse
    {
        $updated = $catalogService->update($service, $request->validated());

        return redirect()
            ->route('hq.services.index')
            ->with('status', "{$updated->name} updated.");
    }

    public function toggle(Request $request, Service $service, ServiceCatalogService $catalogService): RedirectResponse
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $updated = $catalogService->toggleActive($service);
        $state = $updated->is_active ? 'activated' : 'deactivated';

        return redirect()
            ->route('hq.services.index')
            ->with('status', "{$updated->name} {$state}.");
    }

    public function syncBom(SyncServiceBomRequest $request, Service $service, ServiceCatalogService $catalogService): RedirectResponse
    {
        $updated = $catalogService->syncBom($service, $request->validated('items') ?? []);

        return redirect()
            ->route('hq.services.index')
            ->with('status', "Updated recipe for {$updated->name}.");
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
            'branch_id' => $service->branch_id,
            'branch_code' => $service->branch?->code ?? 'Global',
            'is_active' => (bool) $service->is_active,
            'bom' => $service->products
                ->sortBy(static fn (Product $p): string => mb_strtolower($p->name))
                ->map(static fn (Product $p): array => [
                    'product_id' => $p->id,
                    'product' => $p->name,
                    'unit' => $p->unit,
                    'qty_consumed' => Money::round((string) $p->pivot->qty_consumed),
                ])
                ->values()
                ->all(),
        ];
    }
}
