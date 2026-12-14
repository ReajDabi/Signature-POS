<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

final class ProductService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, unit: string, is_active: bool}  $data
     */
    public function create(array $data): Product
    {
        return DB::transaction(function () use ($data): Product {
            $product = Product::create([
                'name' => $data['name'],
                'unit' => $data['unit'],
                'source_branch_id' => null,
                'is_active' => $data['is_active'],
            ]);

            $this->audit->record(
                'product.created',
                $product,
                null,
                $this->snapshot($product),
            );

            return $product;
        });
    }

    /**
     * @param  array{name: string, unit: string, is_active: bool}  $data
     */
    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $before = $this->snapshot($product);

            $product->fill([
                'name' => $data['name'],
                'unit' => $data['unit'],
                'is_active' => $data['is_active'],
            ]);
            $product->save();

            $after = $this->snapshot($product);

            if ($before !== $after) {
                $this->audit->record('product.updated', $product, $before, $after);
            }

            return $product;
        });
    }

    public function toggleActive(Product $product): Product
    {
        return $this->update($product, [
            'name' => $product->name,
            'unit' => $product->unit,
            'is_active' => ! $product->is_active,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Product $product): array
    {
        return [
            'name' => $product->name,
            'unit' => $product->unit,
            'is_active' => (bool) $product->is_active,
        ];
    }
}
