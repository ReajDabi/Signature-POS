<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hq\StoreHqProductRequest;
use App\Http\Requests\Hq\UpdateHqProductRequest;
use App\Models\BranchInventory;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $products = Product::query()
            ->with(['sourceBranch', 'branchInventories.branch'])
            ->withCount('services')
            ->orderBy('name')
            ->get();

        $initialProducts = $products->isNotEmpty()
            ? $products->map(fn (Product $product): array => $this->mapProduct($product))->values()->all()
            : $this->fallbackProducts();

        return view('hq.products.index', [
            'initialProducts' => $initialProducts,
        ]);
    }

    public function store(StoreHqProductRequest $request, ProductService $productService): RedirectResponse
    {
        $product = $productService->create($request->validated());

        return redirect()
            ->route('hq.products.index')
            ->with('status', "{$product->name} added.");
    }

    public function update(UpdateHqProductRequest $request, Product $product, ProductService $productService): RedirectResponse
    {
        $updated = $productService->update($product, $request->validated());

        return redirect()
            ->route('hq.products.index')
            ->with('status', "{$updated->name} updated.");
    }

    public function toggle(Request $request, Product $product, ProductService $productService): RedirectResponse
    {
        abort_unless($request->user()?->isHq() ?? false, 403);

        $updated = $productService->toggleActive($product);
        $state = $updated->is_active ? 'activated' : 'deactivated';

        return redirect()
            ->route('hq.products.index')
            ->with('status', "{$updated->name} {$state}.");
    }

    /**
     * @return array<string, mixed>
     */
    private function mapProduct(Product $product): array
    {
        $inventories = $product->branchInventories;
        $totalQty = $inventories->sum(static fn (BranchInventory $inv): float => (float) $inv->qty_on_hand);

        $lowestStatus = 'ok';
        $lowestBranch = 'All';
        $lowestRank = 2;

        foreach ($inventories as $inventory) {
            $status = (float) $inventory->qty_on_hand <= 0
                ? 'out'
                : ($inventory->isLow() ? 'low' : 'ok');

            $rank = match ($status) {
                'out' => 0,
                'low' => 1,
                default => 2,
            };

            if ($rank < $lowestRank) {
                $lowestRank = $rank;
                $lowestStatus = $status;
                $lowestBranch = $inventory->branch?->code ?? 'All';
            }
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'unit' => $product->unit,
            'used_in' => (int) $product->services_count,
            'source_branch_code' => $product->sourceBranch?->code,
            'lowest_status' => $lowestStatus,
            'lowest_branch' => $lowestBranch,
            'total_qty' => number_format($totalQty, 2, '.', ''),
            'is_active' => (bool) $product->is_active,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fallbackProducts(): array
    {
        return [
            [
                'id' => 1,
                'name' => 'Hair Serum 100ml',
                'unit' => 'bottle',
                'used_in' => 2,
                'source_branch_code' => null,
                'lowest_status' => 'low',
                'lowest_branch' => 'TCC',
                'total_qty' => '14.00',
                'is_active' => true,
            ],
            [
                'id' => 2,
                'name' => 'Rebond Cream',
                'unit' => 'jar',
                'used_in' => 1,
                'source_branch_code' => null,
                'lowest_status' => 'ok',
                'lowest_branch' => 'All',
                'total_qty' => '28.00',
                'is_active' => true,
            ],
        ];
    }
}
