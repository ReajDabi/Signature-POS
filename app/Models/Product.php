<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Global HQ product catalog. Stock lives per branch in BranchInventory. */
class Product extends Model
{
    protected $fillable = ['name', 'unit', 'source_branch_id', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'service_products')->withPivot('qty_consumed');
    }

    public function branchInventories(): HasMany
    {
        return $this->hasMany(BranchInventory::class);
    }
}
