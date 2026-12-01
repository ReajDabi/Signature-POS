<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class AuditFormatter
{
    private const TIMEZONE = 'Asia/Manila';

    /** @var array<string, string> */
    private const ACTION_LABELS = [
        'transaction.completed' => 'Sale Completed',
        'transaction.voided' => 'Transaction Voided',
        'service.created' => 'Service Created',
        'service.updated' => 'Service Updated',
        'service.deactivated' => 'Service Deactivated',
        'service.bom_synced' => 'Service Recipe Updated',
        'product.created' => 'Product Created',
        'product.updated' => 'Product Updated',
        'inventory.restocked' => 'Inventory Restocked',
        'inventory.adjusted' => 'Inventory Adjusted',
        'inventory.deducted' => 'Inventory Deducted',
        'commission.marked_paid' => 'Commission Marked Paid',
        'discount.created' => 'Discount Created',
        'discount.updated' => 'Discount Updated',
        'branch.created' => 'Branch Created',
        'branch.updated' => 'Branch Updated',
        'user.created' => 'User Account Created',
        'user.updated' => 'User Account Updated',
        'user.deactivated' => 'User Account Deactivated',
        'user.password_changed' => 'User Password Changed',
        'import.completed' => 'CSV Import Completed',
        'import.failed' => 'CSV Import Failed',
    ];

    /** @var array<string, string> */
    private const FIELD_LABELS = [
        'username' => 'Username',
        'name' => 'Name',
        'email' => 'Email Address',
        'role' => 'Role',
        'branch_id' => 'Branch',
        'is_active' => 'Account Status',
        'password_changed' => 'Password',
        'status' => 'Status',
        'reason' => 'Reason',
        'subtotal' => 'Subtotal',
        'discount' => 'Discount',
        'total' => 'Total Amount',
        'amount' => 'Amount',
        'price' => 'Price',
        'unit_price' => 'Unit Price',
        'line_total' => 'Line Total',
        'commission_rate' => 'Commission Rate',
        'rate' => 'Commission Rate',
        'qty_on_hand' => 'Stock on Hand',
        'low_stock_threshold' => 'Low-Stock Threshold',
        'qty_consumed' => 'Quantity Consumed',
        'qty' => 'Quantity',
        'filename' => 'File Name',
        'imported' => 'Rows Imported',
        'failed' => 'Rows Failed',
        'total_rows' => 'Total Rows',
        'is_paid' => 'Payout Status',
        'paid_at' => 'Paid At',
        'category' => 'Category',
        'duration_min' => 'Duration (Minutes)',
        'code' => 'Branch Code',
        'address' => 'Address',
        'type' => 'Discount Type',
        'value' => 'Discount Value',
    ];

    /** @var array<int, string> */
    private const CURRENCY_FIELDS = [
        'subtotal', 'discount', 'total', 'amount', 'price', 'unit_price', 'line_total',
    ];

    /** @var array<int, string> */
    private const PERCENT_FIELDS = [
        'commission_rate', 'rate',
    ];

    /** @var array<int, string> */
    private const HIDDEN_FIELDS = [
        'id', 'password', 'remember_token', 'updated_at', 'created_at',
    ];

    /** @var array<int, string>|null */
    private ?array $branchMap = null;

    /**
     * Format a single AuditLog model for display in HQ or Branch Manager portals.
     *
     * @return array<string, mixed>
     */
    public function format(AuditLog $log): array
    {
        $createdAt = CarbonImmutable::instance($log->created_at)->setTimezone(self::TIMEZONE);
        $actionLabel = $this->humanizeAction($log->action);
        $subjectLabel = $this->humanizeSubject($log->subject_type, $log->subject_id);
        $diffs = $this->buildDiff($log->old_value, $log->new_value);

        return [
            'id' => $log->id,
            'timestamp' => $createdAt->format('Y-m-d H:i'),
            'date' => $createdAt->format('Y-m-d'),
            'branch_id' => $log->branch_id,
            'branch_code' => $log->branch?->code ?? 'HQ',
            'branch_name' => $log->branch?->name ?? 'HQ Global',
            'user_name' => $log->user?->name ?? 'System',
            'action' => $log->action,
            'action_label' => $actionLabel,
            'tone' => $this->actionTone($log->action),
            'subject' => $subjectLabel,
            'summary' => $this->buildSummary($actionLabel, $subjectLabel, $diffs),
            'diffs' => $diffs,
            'ip_address' => $log->ip_address ?? '—',
        ];
    }

    public function humanizeAction(string $action): string
    {
        if (isset(self::ACTION_LABELS[$action])) {
            return self::ACTION_LABELS[$action];
        }

        return Str::of($action)
            ->replace(['.', '_', '-'], ' ')
            ->title()
            ->value();
    }

    public function actionTone(string $action): string
    {
        if (Str::contains($action, ['voided', 'deactivated', 'failed', 'deleted'])) {
            return 'danger';
        }

        if (Str::contains($action, ['paid', 'completed', 'restocked', 'created'])) {
            return 'success';
        }

        return 'gold';
    }

    public function humanizeSubject(?string $subjectType, mixed $subjectId): string
    {
        if ($subjectType === null || $subjectType === '') {
            return 'System Event';
        }

        $label = match ($subjectType) {
            'BranchInventory' => 'Inventory Item',
            'TransactionItem' => 'Ticket Line Item',
            'AuditLog' => 'Audit Record',
            default => Str::headline($subjectType),
        };

        return $subjectId !== null ? "{$label} #{$subjectId}" : $label;
    }

    /**
     * Build a structured field-by-field before/after diff list with business-friendly labels and values.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @return array<int, array{field: string, before: string, after: string}>
     */
    public function buildDiff(?array $old, ?array $new): array
    {
        $oldValues = $old ?? [];
        $newValues = $new ?? [];
        $keys = array_values(array_unique(array_merge(array_keys($oldValues), array_keys($newValues))));

        $hasBefore = $oldValues !== [];
        $hasAfter = $newValues !== [];
        $rows = [];

        foreach ($keys as $key) {
            $keyString = (string) $key;
            if (in_array($keyString, self::HIDDEN_FIELDS, true)) {
                continue;
            }

            $rawBefore = $oldValues[$key] ?? null;
            $rawAfter = $newValues[$key] ?? null;

            // On updates where both snapshots exist, skip fields whose values did not change.
            if ($hasBefore && $hasAfter && $rawBefore === $rawAfter) {
                continue;
            }

            $rows[] = [
                'field' => $this->humanizeField($keyString),
                'before' => $hasBefore && array_key_exists($key, $oldValues)
                    ? $this->formatValue($keyString, $rawBefore)
                    : '—',
                'after' => $hasAfter && array_key_exists($key, $newValues)
                    ? $this->formatValue($keyString, $rawAfter)
                    : '—',
            ];
        }

        return $rows;
    }

    /**
     * Return all canonical action filter options with human-readable labels.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function actionOptions(): array
    {
        $options = [];
        foreach (self::ACTION_LABELS as $slug => $label) {
            $options[] = ['value' => $slug, 'label' => $label];
        }

        return $options;
    }

    private function humanizeField(string $key): string
    {
        if (isset(self::FIELD_LABELS[$key])) {
            return self::FIELD_LABELS[$key];
        }

        return Str::headline($key);
    }

    private function formatValue(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if ($key === 'password_changed' && is_bool($value)) {
            return $value ? 'Updated' : 'Unchanged';
        }

        if ($key === 'is_active' && is_bool($value)) {
            return $value ? 'Active' : 'Inactive';
        }

        if ($key === 'is_paid' && is_bool($value)) {
            return $value ? 'Paid' : 'Unpaid';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if ($key === 'role' && is_string($value)) {
            return UserRole::tryFrom($value)?->label() ?? Str::headline($value);
        }

        if ($key === 'branch_id' && is_numeric($value)) {
            return $this->resolveBranchLabel((int) $value);
        }

        if ($key === 'status' && is_string($value)) {
            return Str::headline($value);
        }

        if (in_array($key, self::CURRENCY_FIELDS, true) && is_numeric($value)) {
            return '₱ '.number_format((float) $value, 2);
        }

        if (in_array($key, self::PERCENT_FIELDS, true) && is_numeric($value)) {
            return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.').'%';
        }

        if (is_array($value)) {
            return collect($value)
                ->map(fn (mixed $v, mixed $k): string => is_string($k) ? Str::headline($k).': '.$this->scalarToString($v) : $this->scalarToString($v))
                ->implode(', ');
        }

        return $this->scalarToString($value);
    }

    private function scalarToString(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return (string) $value;
    }

    private function resolveBranchLabel(int $branchId): string
    {
        if ($this->branchMap === null) {
            $this->branchMap = Branch::query()
                ->get(['id', 'code', 'name'])
                ->mapWithKeys(fn (Branch $b): array => [$b->id => "{$b->name} ({$b->code})"])
                ->all();
        }

        return $this->branchMap[$branchId] ?? "Branch #{$branchId}";
    }

    /**
     * @param  array<int, array{field: string, before: string, after: string}>  $diffs
     */
    private function buildSummary(string $actionLabel, string $subjectLabel, array $diffs): string
    {
        if ($diffs === []) {
            return "{$actionLabel} on {$subjectLabel}";
        }

        $first = $diffs[0];
        if ($first['before'] !== '—' && $first['after'] !== '—') {
            $base = "{$first['field']}: {$first['before']} → {$first['after']}";
        } elseif ($first['after'] !== '—') {
            $base = "{$first['field']}: {$first['after']}";
        } else {
            $base = "{$first['field']}: {$first['before']}";
        }

        $extra = count($diffs) - 1;

        return $extra > 0 ? "{$base} (+{$extra} more)" : $base;
    }
}
