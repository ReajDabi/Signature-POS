<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Scopes\BranchOrGlobalScope;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope as ScopeAttribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Scope;

/** branch_id null = global HQ discount/promo; otherwise scoped to a single branch. */
class Discount extends Model
{
    use BelongsToBranch;

    protected $attributes = [
        'kind' => DiscountKind::Discount->value,
        'is_active' => true,
    ];

    protected $fillable = [
        'branch_id',
        'label',
        'kind',
        'type',
        'value',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => DiscountKind::class,
            'type' => DiscountType::class,
            'value' => 'decimal:2',
            'is_active' => 'boolean',
            'starts_at' => 'date',
            'ends_at' => 'date',
        ];
    }

    protected static function tenantScope(): Scope
    {
        return new BranchOrGlobalScope;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function isGlobal(): bool
    {
        return $this->branch_id === null;
    }

    #[ScopeAttribute]
    protected function activeOn(Builder $query, CarbonInterface|string $date): Builder
    {
        $day = $date instanceof CarbonInterface
            ? $date->toDateString()
            : CarbonImmutable::parse($date, 'Asia/Manila')->toDateString();

        return $query
            ->where('is_active', true)
            ->where(fn (Builder $q): Builder => $q->whereNull('starts_at')->orWhereDate('starts_at', '<=', $day))
            ->where(fn (Builder $q): Builder => $q->whereNull('ends_at')->orWhereDate('ends_at', '>=', $day));
    }
}
