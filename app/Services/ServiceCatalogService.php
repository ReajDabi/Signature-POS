<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\Service;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class ServiceCatalogService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, category: string, price: string, duration_min: int|string, scope: string, branch_id: int|string|null, is_active: bool}  $data
     */
    public function create(array $data): Service
    {
        return DB::transaction(function () use ($data): Service {
            $branchId = $data['scope'] === 'branch' ? (int) $data['branch_id'] : null;

            $service = Service::create([
                'branch_id' => $branchId,
                'name' => $data['name'],
                'category' => $data['category'],
                'price' => Money::round((string) $data['price']),
                'duration_min' => (int) $data['duration_min'],
                'is_active' => $data['is_active'],
            ]);

            $this->audit->record(
                'service.created',
                $service,
                null,
                $this->snapshot($service),
            );

            return $service->fresh(['branch', 'products']);
        });
    }

    /**
     * @param  array{name: string, category: string, price: string, duration_min: int|string, scope: string, branch_id: int|string|null, is_active: bool}  $data
     */
    public function update(Service $service, array $data): Service
    {
        return DB::transaction(function () use ($service, $data): Service {
            $previousActive = (bool) $service->is_active;
            $before = $this->snapshot($service);

            $branchId = $data['scope'] === 'branch' ? (int) $data['branch_id'] : null;
            $deactivated = $previousActive && ! $data['is_active'];

            if ($service->branch_id !== $branchId) {
                $service->forceFill(['branch_id' => $branchId]);
                $service->saveQuietly();
            }

            $service->fill([
                'name' => $data['name'],
                'category' => $data['category'],
                'price' => Money::round((string) $data['price']),
                'duration_min' => (int) $data['duration_min'],
                'is_active' => $data['is_active'],
            ]);
            $service->save();

            $after = $this->snapshot($service);

            if ($before !== $after) {
                $this->audit->record('service.updated', $service, $before, $after);
            }

            if ($deactivated) {
                $this->audit->record(
                    'service.deactivated',
                    $service,
                    ['is_active' => true],
                    ['is_active' => false],
                );
            }

            return $service->fresh(['branch', 'products']);
        });
    }

    public function toggleActive(Service $service): Service
    {
        return $this->update($service, [
            'name' => $service->name,
            'category' => $service->category,
            'price' => (string) $service->price,
            'duration_min' => $service->duration_min,
            'scope' => $service->branch_id === null ? 'global' : 'branch',
            'branch_id' => $service->branch_id,
            'is_active' => ! $service->is_active,
        ]);
    }

    /**
     * @param  array<int, array{product_id: int|string, qty_consumed: int|float|string}>  $items
     */
    public function syncBom(Service $service, array $items): Service
    {
        return DB::transaction(function () use ($service, $items): Service {
            $service->load('products');
            $before = $this->bomSnapshot($service);

            $syncPayload = [];
            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                $syncPayload[$productId] = [
                    'qty_consumed' => Money::round((string) $item['qty_consumed']),
                ];
            }

            $service->products()->sync($syncPayload);
            $service->load('products');

            $after = $this->bomSnapshot($service);

            if ($before !== $after) {
                $this->audit->record('service.bom_synced', $service, $before, $after);
            }

            return $service->fresh(['branch', 'products']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Service $service): array
    {
        return [
            'name' => $service->name,
            'category' => $service->category,
            'price' => Money::round((string) $service->price),
            'duration_min' => (int) $service->duration_min,
            'branch_id' => $service->branch_id,
            'is_active' => (bool) $service->is_active,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function bomSnapshot(Service $service): array
    {
        return $service->products
            ->sortBy(static fn (Product $p): string => mb_strtolower($p->name))
            ->mapWithKeys(static fn (Product $p): array => [
                $p->name => Money::round((string) $p->pivot->qty_consumed).' '.$p->unit,
            ])
            ->all();
    }
}
