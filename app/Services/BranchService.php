<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;

final class BranchService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array{name: string, code: string, address: string|null, is_active: bool} $data */
    public function create(array $data): Branch
    {
        return DB::transaction(function () use ($data): Branch {
            $branch = Branch::create([
                'name' => $data['name'],
                'code' => $data['code'],
                'address' => $data['address'],
                'is_active' => $data['is_active'],
            ]);

            $this->audit->record('branch.created', $branch, null, $this->snapshot($branch));

            return $branch->fresh();
        });
    }

    /** @param array{name: string, code: string, address: string|null, is_active: bool} $data */
    public function update(Branch $branch, array $data): Branch
    {
        return DB::transaction(function () use ($branch, $data): Branch {
            $before = $this->snapshot($branch);

            $branch->fill([
                'name' => $data['name'],
                'code' => $data['code'],
                'address' => $data['address'],
                'is_active' => $data['is_active'],
            ]);
            $branch->save();

            $after = $this->snapshot($branch);

            if ($before !== $after) {
                $this->audit->record('branch.updated', $branch, $before, $after);
            }

            return $branch->fresh();
        });
    }

    public function toggleActive(Branch $branch): Branch
    {
        return $this->update($branch, [
            'name' => $branch->name,
            'code' => $branch->code,
            'address' => $branch->address,
            'is_active' => ! $branch->is_active,
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(Branch $branch): array
    {
        return [
            'name' => $branch->name,
            'code' => $branch->code,
            'address' => $branch->address,
            'is_active' => (bool) $branch->is_active,
        ];
    }
}
