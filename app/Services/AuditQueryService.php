<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class AuditQueryService
{
    private const TIMEZONE = 'Asia/Manila';

    public function __construct(private readonly AuditFormatter $formatter) {}

    /**
     * Query audit logs scoped to the current tenant context and return human-readable entries.
     *
     * @param  array{search?: string|null, branch_id?: int|string|null, action?: string|null, date_from?: string|null, date_to?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function list(array $filters = [], bool $isHq = false): array
    {
        $baseQuery = AuditLog::query();

        $branchFilter = $filters['branch_id'] ?? null;
        if ($isHq && $branchFilter !== null && $branchFilter !== '' && $branchFilter !== 'all') {
            if ($branchFilter === 'hq') {
                $baseQuery->whereNull('branch_id');
            } else {
                $baseQuery->where('branch_id', (int) $branchFilter);
            }
        }

        $availableActions = (clone $baseQuery)
            ->select('action')
            ->distinct()
            ->pluck('action')
            ->map(fn (string $action): array => [
                'value' => $action,
                'label' => $this->formatter->humanizeAction($action),
            ])
            ->sortBy('label')
            ->values()
            ->all();

        $query = (clone $baseQuery)
            ->with([
                'branch:id,code,name',
                'user' => fn ($q) => $q->withoutGlobalScopes()->select(['id', 'name', 'username']),
            ])
            ->latest('created_at')
            ->latest('id');

        $actionFilter = $filters['action'] ?? null;
        if (is_string($actionFilter) && $actionFilter !== '' && $actionFilter !== 'all') {
            $query->where('action', $actionFilter);
        }

        $dateFrom = $filters['date_from'] ?? null;
        if (is_string($dateFrom) && $dateFrom !== '') {
            $start = CarbonImmutable::createFromFormat('Y-m-d', $dateFrom, self::TIMEZONE)->startOfDay();
            $query->where('created_at', '>=', $start);
        }

        $dateTo = $filters['date_to'] ?? null;
        if (is_string($dateTo) && $dateTo !== '') {
            $end = CarbonImmutable::createFromFormat('Y-m-d', $dateTo, self::TIMEZONE)->endOfDay();
            $query->where('created_at', '<=', $end);
        }

        $entries = $query
            ->limit(250)
            ->get()
            ->map(fn (AuditLog $log): array => $this->formatter->format($log));

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $needle = Str::lower($search);
            $entries = $entries->filter(function (array $entry) use ($needle): bool {
                $haystack = Str::lower(implode(' ', [
                    $entry['user_name'],
                    $entry['action'],
                    $entry['action_label'],
                    $entry['subject'],
                    $entry['summary'],
                    $entry['branch_code'],
                    $entry['ip_address'],
                ]));

                return Str::contains($haystack, $needle);
            })->values();
        }

        $branches = $isHq
            ? Branch::query()->orderBy('code')->get(['id', 'code', 'name'])->map(fn (Branch $b): array => [
                'id' => (string) $b->id,
                'code' => $b->code,
                'name' => $b->name,
            ])->values()->all()
            : [];

        return [
            'entries' => $entries->values()->all(),
            'branches' => $branches,
            'actions' => $availableActions,
            'filters' => [
                'search' => $search,
                'branch_id' => $branchFilter !== null && $branchFilter !== '' ? (string) $branchFilter : 'all',
                'action' => is_string($actionFilter) && $actionFilter !== '' ? $actionFilter : 'all',
                'date_from' => is_string($dateFrom) ? $dateFrom : '',
                'date_to' => is_string($dateTo) ? $dateTo : '',
            ],
        ];
    }
}
