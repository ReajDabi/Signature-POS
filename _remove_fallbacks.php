<?php

declare(strict_types=1);

function replaceExact(string $file, string $search, string $replace): void
{
    $content = file_get_contents($file);
    if ($content === false) {
        fwrite(STDERR, "Cannot read {$file}\n");
        exit(1);
    }
    $count = substr_count($content, $search);
    if ($count !== 1) {
        fwrite(STDERR, "Expected 1 match in {$file}, found {$count}.\nSnippet: ".substr($search, 0, 120)."\n");
        exit(1);
    }
    file_put_contents($file, str_replace($search, $replace, $content));
    echo "Updated {$file}\n";
}

function removeMethod(string $file, string $methodName): void
{
    $content = file_get_contents($file);
    if ($content === false) {
        fwrite(STDERR, "Cannot read {$file}\n");
        exit(1);
    }

    $tokens = token_get_all($content);
    $offsets = [];
    $pos = 0;
    foreach ($tokens as $idx => $tok) {
        $offsets[$idx] = $pos;
        $pos += is_array($tok) ? strlen($tok[1]) : strlen($tok);
    }

    $matches = [];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && ((is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) || $tokens[$j] === '&')) {
            $j++;
        }
        if ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $methodName) {
            $matches[] = [$i, $j];
        }
    }

    if (count($matches) !== 1) {
        fwrite(STDERR, "Expected 1 method {$methodName}() in {$file}, found ".count($matches)."\n");
        exit(1);
    }

    [$funcIdx, $nameIdx] = $matches[0];

    $startIdx = $funcIdx - 1;
    $sawDoc = false;
    while ($startIdx >= 0) {
        $t = $tokens[$startIdx];
        if (is_array($t) && in_array($t[0], [T_PRIVATE, T_PROTECTED, T_PUBLIC, T_STATIC, T_FINAL], true)) {
            $startIdx--;

            continue;
        }
        if (is_array($t) && $t[0] === T_WHITESPACE) {
            $prev = $startIdx - 1;
            while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                $prev--;
            }
            if ($prev >= 0 && is_array($tokens[$prev]) && (
                in_array($tokens[$prev][0], [T_PRIVATE, T_PROTECTED, T_PUBLIC, T_STATIC, T_FINAL], true)
                || (! $sawDoc && $tokens[$prev][0] === T_DOC_COMMENT)
            )) {
                $startIdx = $prev;

                continue;
            }
            break;
        }
        if (! $sawDoc && is_array($t) && $t[0] === T_DOC_COMMENT) {
            $sawDoc = true;
            $startIdx--;

            continue;
        }
        break;
    }

    $startByte = $offsets[$startIdx + 1];
    while ($startByte > 0 && ($content[$startByte - 1] === ' ' || $content[$startByte - 1] === "\t")) {
        $startByte--;
    }
    if ($startByte > 0 && $content[$startByte - 1] === "\n") {
        $startByte--;
    }

    $k = $nameIdx;
    while ($k < $count && $tokens[$k] !== '{') {
        $k++;
    }
    $depth = 0;
    for (; $k < $count; $k++) {
        $t = $tokens[$k];
        if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($t === '}') {
            $depth--;
            if ($depth === 0) {
                break;
            }
        }
    }

    $endByte = $offsets[$k] + 1;
    while ($endByte < strlen($content) && ($content[$endByte] === "\r" || $content[$endByte] === "\n")) {
        $endByte++;
    }

    file_put_contents($file, substr($content, 0, $startByte).substr($content, $endByte));
    echo "Removed {$methodName}() from {$file}\n";
}

function insertAfterTemplateBlock(string $file, string $openNeedle, string $snippet): void
{
    $content = file_get_contents($file);
    $start = strpos($content, $openNeedle);
    if ($start === false) {
        fwrite(STDERR, "Template needle not found in {$file}\n");
        exit(1);
    }
    preg_match_all('/<\/?template\b[^>]*>/i', $content, $matches, PREG_OFFSET_CAPTURE, $start);
    $depth = 0;
    $endOffset = null;
    foreach ($matches[0] as [$tag, $offset]) {
        if (str_starts_with(strtolower($tag), '</')) {
            $depth--;
        } else {
            $depth++;
        }
        if ($depth === 0) {
            $endOffset = $offset + strlen($tag);
            break;
        }
    }
    if ($endOffset === null) {
        fwrite(STDERR, "Closing </template> not found in {$file}\n");
        exit(1);
    }
    file_put_contents($file, substr($content, 0, $endOffset)."\n".$snippet.substr($content, $endOffset));
    echo "Inserted empty state after template in {$file}\n";
}

function insertBeforeClosingTbody(string $file, string $markerText, string $rowTemplate): void
{
    $content = file_get_contents($file);
    $markerPos = strpos($content, $markerText);
    if ($markerPos === false || substr_count($content, $markerText) !== 1) {
        fwrite(STDERR, "Expected 1 marker '{$markerText}' in {$file}\n");
        exit(1);
    }
    $tbodyEnd = strpos($content, '</tbody>', $markerPos);
    if ($tbodyEnd === false) {
        fwrite(STDERR, "Closing </tbody> not found after marker in {$file}\n");
        exit(1);
    }
    $theadStart = strrpos(substr($content, 0, $markerPos), '<thead');
    $colspan = 10;
    if ($theadStart !== false) {
        $theadEnd = strpos($content, '</thead>', $theadStart);
        if ($theadEnd !== false) {
            $cols = preg_match_all('/<th\b/i', substr($content, $theadStart, $theadEnd - $theadStart));
            if ($cols > 0) {
                $colspan = $cols;
            }
        }
    }
    $row = str_replace('{{COLSPAN}}', (string) $colspan, $rowTemplate);
    file_put_contents($file, substr($content, 0, $tbodyEnd).$row."\n".substr($content, $tbodyEnd));
    echo "Inserted empty row (colspan={$colspan}) into {$file}\n";
}

// 1. app/Services/ManagerDashboardService.php
replaceExact(
    'app/Services/ManagerDashboardService.php',
    <<<'PHP'
        $hasData = Transaction::query()->exists()
            || BranchInventory::query()->exists()
            || Technician::query()->exists();

        if (! $hasData) {
            return $this->fallbackDashboard();
        }

PHP,
    ''
);
replaceExact(
    'app/Services/ManagerDashboardService.php',
    <<<'PHP'
        if ($lowStockItems === []) {
            $lowStockItems = $this->fallbackDashboard()['lowStockItems'];
        }

PHP,
    ''
);
removeMethod('app/Services/ManagerDashboardService.php', 'fallbackDashboard');

// 2. app/Http/Controllers/Manager/InventoryController.php
file_put_contents(
    'app/Http/Controllers/Manager/InventoryController.php',
    <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\UpdateBranchInventoryRequest;
use App\Models\BranchInventory;
use App\Models\InventoryLog;
use App\Services\InventoryAdjustmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user === null || $user->branch_id === null, 403);

        $branch = $user->branch;
        $branchLabel = $branch !== null
            ? "{$branch->name} · {$branch->code}"
            : 'Branch Scope';

        $inventories = BranchInventory::query()
            ->where('branch_id', $user->branch_id)
            ->with(['product' => static fn ($query) => $query->withCount('services')])
            ->get()
            ->sortBy(static fn (BranchInventory $inv): string => mb_strtolower($inv->product?->name ?? ''))
            ->values();

        $initialInventory = $inventories->map(static fn (BranchInventory $inv): array => [
            'id' => $inv->id,
            'product' => $inv->product?->name ?? 'Unknown Product',
            'unit' => $inv->product?->unit ?? 'pcs',
            'qty_on_hand' => number_format((float) $inv->qty_on_hand, 2, '.', ''),
            'low_stock_threshold' => number_format((float) $inv->low_stock_threshold, 2, '.', ''),
            'used_in' => (int) ($inv->product?->services_count ?? 0),
        ])->all();

        $initialLogs = InventoryLog::query()
            ->where('branch_id', $user->branch_id)
            ->with(['product', 'user'])
            ->latest('created_at')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(static function (InventoryLog $log): array {
                $delta = (float) $log->change_qty;
                $formatted = number_format($delta, 2, '.', '');

                return [
                    'id' => $log->id,
                    'time' => $log->created_at?->timezone('Asia/Manila')->format('M d, h:i A') ?? '—',
                    'product' => $log->product?->name ?? 'Unknown Product',
                    'change' => $delta > 0 ? '+'.$formatted : $formatted,
                    'unit' => $log->product?->unit ?? 'pcs',
                    'reason' => $log->reason,
                    'user' => $log->user?->name ?? 'System',
                ];
            })
            ->all();

        return view('manager.inventory.index', [
            'branchLabel' => $branchLabel,
            'initialInventory' => $initialInventory,
            'initialLogs' => $initialLogs,
        ]);
    }

    public function update(
        UpdateBranchInventoryRequest $request,
        BranchInventory $inventory,
        InventoryAdjustmentService $adjustmentService,
    ): RedirectResponse {
        $updated = $adjustmentService->adjust($inventory, $request->validated(), $request->user());
        $productName = $updated->product?->name ?? 'Item';

        return redirect()
            ->route('manager.inventory.index')
            ->with('status', "Updated {$productName} stock.");
    }
}

PHP
);
echo "Updated app/Http/Controllers/Manager/InventoryController.php\n";

// 3. app/Http/Controllers/Manager/TransactionController.php
replaceExact(
    'app/Http/Controllers/Manager/TransactionController.php',
    <<<'PHP'
        $initialTransactions = $rows->isEmpty()
            ? $this->fallbackTransactions()
            : $rows->map(fn (Transaction $tx): array => $this->mapTransaction($tx))->values()->all();
PHP,
    <<<'PHP'
        $initialTransactions = $rows
            ->map(fn (Transaction $tx): array => $this->mapTransaction($tx))
            ->values()
            ->all();
PHP
);
removeMethod('app/Http/Controllers/Manager/TransactionController.php', 'fallbackTransactions');

// 4. app/Http/Controllers/Manager/TechnicianController.php
replaceExact(
    'app/Http/Controllers/Manager/TechnicianController.php',
    <<<'PHP'
        if ($technicians->isEmpty() && $commissions->isEmpty()) {
            return view('manager.technicians.index', [
                'branchLabel' => $branchLabel,
                'initialTechs' => $this->fallbackTechs(),
                'initialCommissions' => $this->fallbackCommissions(),
            ]);
        }

PHP,
    ''
);
removeMethod('app/Http/Controllers/Manager/TechnicianController.php', 'fallbackTechs');
removeMethod('app/Http/Controllers/Manager/TechnicianController.php', 'fallbackCommissions');

// 5. app/Http/Controllers/Manager/CatalogController.php
replaceExact(
    'app/Http/Controllers/Manager/CatalogController.php',
    <<<'PHP'
        $initialDiscounts = $discounts->isNotEmpty()
            ? $discounts->map(fn (Discount $d): array => $this->mapDiscount($d))->values()->all()
            : $this->fallbackDiscounts();

        $initialServices = $services->isNotEmpty()
            ? $services->map(fn (Service $s): array => $this->mapService($s))->values()->all()
            : $this->fallbackServices();
PHP,
    <<<'PHP'
        $initialDiscounts = $discounts
            ->map(fn (Discount $d): array => $this->mapDiscount($d))
            ->values()
            ->all();

        $initialServices = $services
            ->map(fn (Service $s): array => $this->mapService($s))
            ->values()
            ->all();
PHP
);
removeMethod('app/Http/Controllers/Manager/CatalogController.php', 'fallbackDiscounts');
removeMethod('app/Http/Controllers/Manager/CatalogController.php', 'fallbackServices');

// 6. app/Http/Controllers/Cashier/PosController.php
replaceExact(
    'app/Http/Controllers/Cashier/PosController.php',
    <<<'PHP'
        $useFallback = $dbServices === [] || $dbTechnicians === [];

        $services = $useFallback ? [
            ['id' => 1, 'name' => 'Haircut (Women)', 'category' => 'Hair', 'price' => 350, 'duration_min' => 45, 'stock_note' => null, 'stock_status' => 'ok'],
            ['id' => 2, 'name' => 'Haircut (Men)', 'category' => 'Hair', 'price' => 200, 'duration_min' => 30, 'stock_note' => null, 'stock_status' => 'ok'],
            ['id' => 3, 'name' => 'Hair Color (Full)', 'category' => 'Hair', 'price' => 1800, 'duration_min' => 120, 'stock_note' => '7 tubes left', 'stock_status' => 'low'],
            ['id' => 4, 'name' => 'Rebond', 'category' => 'Hair', 'price' => 2500, 'duration_min' => 180, 'stock_note' => '2 jars left', 'stock_status' => 'low'],
            ['id' => 5, 'name' => 'Manicure', 'category' => 'Nail', 'price' => 250, 'duration_min' => 45, 'stock_note' => null, 'stock_status' => 'ok'],
            ['id' => 6, 'name' => 'Pedicure', 'category' => 'Nail', 'price' => 300, 'duration_min' => 60, 'stock_note' => null, 'stock_status' => 'ok'],
            ['id' => 7, 'name' => 'Gel Polish', 'category' => 'Nail', 'price' => 450, 'duration_min' => 60, 'stock_note' => null, 'stock_status' => 'ok'],
            ['id' => 8, 'name' => 'Foot Spa', 'category' => 'Nail', 'price' => 500, 'duration_min' => 60, 'stock_note' => null, 'stock_status' => 'ok'],
            ['id' => 9, 'name' => 'Bridal Makeup Trial', 'category' => 'Branch', 'price' => 1500, 'duration_min' => 90, 'stock_note' => null, 'stock_status' => 'ok'],
        ] : $dbServices;

        $technicians = $useFallback ? [
            ['id' => 1, 'name' => 'Maria Santos', 'rate' => 15],
            ['id' => 2, 'name' => 'Jun Reyes', 'rate' => 12],
            ['id' => 3, 'name' => 'Ana Dela Cruz', 'rate' => 10],
            ['id' => 4, 'name' => 'Liza Mendoza', 'rate' => 10],
        ] : $dbTechnicians;

        $discountOptions = array_merge(
            [['id' => 0, 'label' => 'No Discount', 'scope' => 'none', 'type' => 'none', 'value' => 0]],
            $dbDiscounts !== [] ? $dbDiscounts : [
                ['id' => 1, 'label' => 'Senior citizen 20%', 'scope' => 'global', 'type' => 'percent', 'value' => 20],
                ['id' => 2, 'label' => 'PWD 20%', 'scope' => 'global', 'type' => 'percent', 'value' => 20],
                ['id' => 3, 'label' => 'Holiday Glam 15% Off (HQ Promo)', 'scope' => 'global', 'type' => 'percent', 'value' => 15],
                ['id' => 4, 'label' => 'Payday ₱150 Off (HQ Promo)', 'scope' => 'global', 'type' => 'flat', 'value' => 150],
                ['id' => 5, 'label' => 'Promo 100 off (Branch)', 'scope' => 'branch', 'type' => 'flat', 'value' => 100],
            ],
        );

        return view('cashier.pos', [
            'branchLabel' => $branchLabel,
            'cashierName' => $cashier->name,
            'services' => $services,
            'technicians' => $technicians,
            'discounts' => $discountOptions,
            'hasLiveCatalog' => ! $useFallback,
        ]);
PHP,
    <<<'PHP'
        $discountOptions = array_merge(
            [['id' => 0, 'label' => 'No Discount', 'scope' => 'none', 'type' => 'none', 'value' => 0]],
            $dbDiscounts,
        );

        return view('cashier.pos', [
            'branchLabel' => $branchLabel,
            'cashierName' => $cashier->name,
            'services' => $dbServices,
            'technicians' => $dbTechnicians,
            'discounts' => $discountOptions,
            'hasLiveCatalog' => $dbServices !== [] && $dbTechnicians !== [],
        ]);
PHP
);

// 7. app/Http/Controllers/Cashier/ShiftTransactionController.php
file_put_contents(
    'app/Http/Controllers/Cashier/ShiftTransactionController.php',
    <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Enums\TransactionStatus;
use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ShiftTransactionController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $cashier */
        $cashier = $request->user();
        $cashier->loadMissing('branch');

        $branchLabel = $cashier->branch
            ? "{$cashier->branch->name} · {$cashier->branch->code}"
            : 'Branch POS';

        $startOfDay = CarbonImmutable::now('Asia/Manila')->startOfDay()->utc();
        $endOfDay = CarbonImmutable::now('Asia/Manila')->endOfDay()->utc();

        $dbTransactions = Transaction::with(['items.service', 'items.technician', 'appliedDiscount', 'cashier'])
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->latest('id')
            ->get();

        $formatMoney = static fn (string $amount): string => '₱ '.number_format((float) $amount, 2);

        $cashCollected = '0.00';
        $discountsApplied = '0.00';
        $completedCount = 0;
        $voidedRefs = [];

        $shiftTransactions = $dbTransactions->map(function (Transaction $tx) use (
            &$cashCollected,
            &$discountsApplied,
            &$completedCount,
            &$voidedRefs,
            $formatMoney
        ): array {
            if ($tx->status === TransactionStatus::Completed) {
                $completedCount++;
                $cashCollected = Money::add($cashCollected, (string) $tx->total);
                $discountsApplied = Money::add($discountsApplied, (string) $tx->discount);
            } elseif ($tx->status === TransactionStatus::Voided) {
                $voidedRefs[] = $tx->reference;
            }

            $hasDiscount = Money::compare((string) $tx->discount, '0.00') > 0;
            $discountLabel = $tx->appliedDiscount?->label ? " ({$tx->appliedDiscount->label})" : '';

            return [
                'id' => $tx->id,
                'ref' => $tx->reference,
                'time' => $tx->created_at?->timezone('Asia/Manila')->format('h:i A') ?? '',
                'services' => $tx->items->map(fn ($i) => $i->service?->name ?? 'Service')->unique()->implode(', '),
                'technicians' => $tx->items->map(fn ($i) => $i->technician?->name ?? 'Unassigned')->unique()->implode(', '),
                'subtotal' => $formatMoney((string) $tx->subtotal),
                'discount' => $hasDiscount ? '-'.$formatMoney((string) $tx->discount).$discountLabel : '—',
                'total' => $formatMoney((string) $tx->total),
                'tendered' => $formatMoney((string) $tx->total),
                'change' => '₱ 0.00',
                'status' => $tx->status->value,
                'items' => $tx->items->map(fn ($i): array => [
                    'name' => $i->service?->name ?? 'Service',
                    'qty' => $i->qty,
                    'tech' => $i->technician?->name ?? 'Unassigned',
                    'line' => $formatMoney((string) $i->line_total),
                ])->values()->all(),
            ];
        })->values()->all();

        $kpis = [
            'cash_collected' => $formatMoney($cashCollected),
            'completed_hint' => $completedCount.' completed ticket'.($completedCount === 1 ? '' : 's'),
            'discounts_applied' => $formatMoney($discountsApplied),
            'discount_hint' => 'Today\'s shift discounts',
            'voided_count' => (string) count($voidedRefs),
            'voided_hint' => $voidedRefs !== [] ? implode(', ', $voidedRefs) : 'None today',
        ];

        return view('cashier.transactions.index', [
            'branchLabel' => $branchLabel,
            'cashierName' => $cashier->name,
            'shiftTransactions' => $shiftTransactions,
            'kpis' => $kpis,
        ]);
    }
}

PHP
);
echo "Updated app/Http/Controllers/Cashier/ShiftTransactionController.php\n";

// 8. app/Http/Controllers/Hq/DiscountController.php
replaceExact(
    'app/Http/Controllers/Hq/DiscountController.php',
    <<<'PHP'
        $initialDiscounts = $discounts->isNotEmpty()
            ? $discounts->map(fn (Discount $discount): array => $this->mapDiscount($discount))->values()->all()
            : $this->fallbackDiscounts();

        $branchOptions = $branches->isNotEmpty()
            ? $branches->map(static fn (Branch $branch): array => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
            ])->values()->all()
            : [
                ['id' => 1, 'code' => 'TCC', 'name' => 'Tagum City Center'],
                ['id' => 2, 'code' => 'APK', 'name' => 'Apokon'],
                ['id' => 3, 'code' => 'VSV', 'name' => 'Visayan Village'],
            ];
PHP,
    <<<'PHP'
        $initialDiscounts = $discounts
            ->map(fn (Discount $discount): array => $this->mapDiscount($discount))
            ->values()
            ->all();

        $branchOptions = $branches->map(static fn (Branch $branch): array => [
            'id' => $branch->id,
            'code' => $branch->code,
            'name' => $branch->name,
        ])->values()->all();
PHP
);
removeMethod('app/Http/Controllers/Hq/DiscountController.php', 'fallbackDiscounts');

// 9. app/Http/Controllers/Hq/ProductController.php
replaceExact(
    'app/Http/Controllers/Hq/ProductController.php',
    <<<'PHP'
        $initialProducts = $products->isNotEmpty()
            ? $products->map(fn (Product $product): array => $this->mapProduct($product))->values()->all()
            : $this->fallbackProducts();
PHP,
    <<<'PHP'
        $initialProducts = $products
            ->map(fn (Product $product): array => $this->mapProduct($product))
            ->values()
            ->all();
PHP
);
removeMethod('app/Http/Controllers/Hq/ProductController.php', 'fallbackProducts');

// 10. app/Http/Controllers/Hq/ServiceController.php
replaceExact(
    'app/Http/Controllers/Hq/ServiceController.php',
    <<<'PHP'
        $initialServices = $services->isNotEmpty()
            ? $services->map(fn (Service $service): array => $this->mapService($service))->values()->all()
            : $this->fallbackServices();

        $productOptions = $products->isNotEmpty()
            ? $products->map(static fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'unit' => $product->unit,
            ])->values()->all()
            : $this->fallbackProductOptions();

        $branchOptions = $branches->isNotEmpty()
            ? $branches->map(static fn (Branch $branch): array => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
            ])->values()->all()
            : [
                ['id' => 1, 'code' => 'TCC', 'name' => 'Tagum City Center'],
                ['id' => 2, 'code' => 'APK', 'name' => 'Apokon'],
                ['id' => 3, 'code' => 'VSV', 'name' => 'Visayan Village'],
            ];
PHP,
    <<<'PHP'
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
PHP
);
removeMethod('app/Http/Controllers/Hq/ServiceController.php', 'fallbackServices');
removeMethod('app/Http/Controllers/Hq/ServiceController.php', 'fallbackProductOptions');

// 11. resources/views/manager/imports/index.blade.php
$imports = file_get_contents('resources/views/manager/imports/index.blade.php');
$replaced = preg_replace(
    '#<x-layouts\.app title="CSV Imports" portal="manager" :branchLabel="\$branchLabel \?\? \'Tagum City Center · TCC\'">\s*@php.*?@endphp\s*<div\s+x-data="\{\s*batches: @js\(\$resolvedBatches\),#s',
    "<x-layouts.app title=\"CSV Imports\" portal=\"manager\" :branchLabel=\"\$branchLabel ?? 'Branch Scope'\">\n    <div\n        x-data=\"{\n            batches: @js(\$batches ?? []),",
    $imports,
    1,
    $cnt
);
if ($cnt !== 1 || $replaced === null) {
    fwrite(STDERR, "Failed to replace imports/index.blade.php fallback block (count={$cnt})\n");
    exit(1);
}
file_put_contents('resources/views/manager/imports/index.blade.php', $replaced);
echo "Updated resources/views/manager/imports/index.blade.php\n";
insertBeforeClosingTbody(
    'resources/views/manager/imports/index.blade.php',
    'View Errors',
    <<<'BLADE'
                            <tr x-show="batches.length === 0" x-cloak>
                                <td colspan="{{COLSPAN}}" class="py-8 text-center text-xs text-theme-muted">
                                    No CSV imports yet.
                                </td>
                            </tr>
BLADE
);

// 12. resources/views/manager/catalog/index.blade.php
insertAfterTemplateBlock(
    'resources/views/manager/catalog/index.blade.php',
    '<template x-for="d in filteredDiscounts" :key="d.id">',
    <<<'BLADE'
                <div x-show="filteredDiscounts.length === 0" x-cloak class="col-span-full rounded-2xl border border-dashed border-theme py-10 text-center text-xs text-theme-muted">
                    No discounts or promos yet.
                </div>
BLADE
);
insertBeforeClosingTbody(
    'resources/views/manager/catalog/index.blade.php',
    'HQ Managed',
    <<<'BLADE'
                            <tr x-show="filteredServices.length === 0" x-cloak>
                                <td colspan="{{COLSPAN}}" class="py-8 text-center text-xs text-theme-muted">
                                    No services found.
                                </td>
                            </tr>
BLADE
);

// 13. resources/views/cashier/transactions/index.blade.php
replaceExact(
    'resources/views/cashier/transactions/index.blade.php',
    '<x-layouts.app title="Shift Transactions" portal="cashier" :branchLabel="$branchLabel ?? \'Tagum City Center · TCC\'" :userName="$cashierName ?? \'Cashier\'">',
    '<x-layouts.app title="Shift Transactions" portal="cashier" :branchLabel="$branchLabel ?? \'Branch POS\'" :userName="$cashierName ?? \'Cashier\'">'
);
replaceExact(
    'resources/views/cashier/transactions/index.blade.php',
    "branchLabel: @js(\$branchLabel ?? 'Tagum City Center · TCC'),",
    "branchLabel: @js(\$branchLabel ?? 'Branch POS'),"
);
insertBeforeClosingTbody(
    'resources/views/cashier/transactions/index.blade.php',
    'openReceipt(row)',
    <<<'BLADE'
                        <tr x-show="filtered.length === 0" x-cloak>
                            <td colspan="{{COLSPAN}}" class="py-8 text-center text-xs text-theme-muted">
                                No transactions recorded today.
                            </td>
                        </tr>
BLADE
);

// 14. resources/views/cashier/pos.blade.php
replaceExact(
    'resources/views/cashier/pos.blade.php',
    '<x-layouts.app title="POS Terminal" portal="cashier" :branchLabel="$branchLabel ?? \'Tagum City Center · TCC\'" :userName="$cashierName ?? \'Cashier\'">',
    '<x-layouts.app title="POS Terminal" portal="cashier" :branchLabel="$branchLabel ?? \'Branch POS\'" :userName="$cashierName ?? \'Cashier\'">'
);
replaceExact(
    'resources/views/cashier/pos.blade.php',
    "branchLabel: @js(\$branchLabel ?? 'Tagum City Center · TCC'),",
    "branchLabel: @js(\$branchLabel ?? 'Branch POS'),"
);

// 15. tests/Feature/BranchPortalUiTest.php
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['manager.transactions.index', '/manager/transactions', 'Branch Transactions', 'TX-TCC-041'])]",
    "#[TestWith(['manager.transactions.index', '/manager/transactions', 'Branch Transactions', 'No matching transactions found.'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['manager.inventory.index', '/manager/inventory', 'Branch Inventory', 'Rebond Cream'])]",
    "#[TestWith(['manager.inventory.index', '/manager/inventory', 'Branch Inventory', 'Branch Inventory'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['manager.imports.index', '/manager/imports', 'CSV Imports', 'tcc-nov-restock.csv'])]",
    "#[TestWith(['manager.imports.index', '/manager/imports', 'CSV Imports', 'No CSV imports yet.'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['manager.technicians.index', '/manager/technicians', 'Technicians & Commissions', 'Maria Santos'])]",
    "#[TestWith(['manager.technicians.index', '/manager/technicians', 'Technicians & Commissions', 'Technicians & Commissions'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['manager.catalog.index', '/manager/catalog', 'Branch Discounts', 'Holiday Glam 15% Off'])]",
    "#[TestWith(['manager.catalog.index', '/manager/catalog', 'Branch Discounts', 'No discounts or promos yet.'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    <<<'PHP'
        $this->actingAs($manager)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('Tagum City Center · TCC')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
PHP,
    <<<'PHP'
        $this->actingAs($manager)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('Tagum City Center · TCC')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('TX-TCC-041')
            ->assertDontSee('tcc-nov-restock.csv')
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
PHP
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['cashier.pos', '/cashier', 'Current Ticket', 'Holiday Glam 15% Off (HQ Promo)'])]",
    "#[TestWith(['cashier.pos', '/cashier', 'Current Ticket', 'No matching services found.'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    "#[TestWith(['cashier.transactions.index', '/cashier/transactions', 'Shift Transactions', 'TX-TCC-041'])]",
    "#[TestWith(['cashier.transactions.index', '/cashier/transactions', 'Shift Transactions', 'No transactions recorded today.'])]"
);
replaceExact(
    'tests/Feature/BranchPortalUiTest.php',
    <<<'PHP'
        $this->actingAs($cashier)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('Tagum City Center · TCC')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
PHP,
    <<<'PHP'
        $this->actingAs($cashier)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('Tagum City Center · TCC')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('TX-TCC-041')
            ->assertDontSee('Holiday Glam 15% Off (HQ Promo)')
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
PHP
);

// 16. tests/Feature/HqPortalUiTest.php
replaceExact(
    'tests/Feature/HqPortalUiTest.php',
    "#[TestWith(['hq.services.index', '/hq/services', 'Global Services & BOM', 'Hair Color (Full)'])]",
    "#[TestWith(['hq.services.index', '/hq/services', 'Global Services & BOM', 'Global Services & BOM'])]"
);
replaceExact(
    'tests/Feature/HqPortalUiTest.php',
    "#[TestWith(['hq.products.index', '/hq/products', 'Global Products', 'Hair Serum 100ml'])]",
    "#[TestWith(['hq.products.index', '/hq/products', 'Global Products', 'Global Products'])]"
);
replaceExact(
    'tests/Feature/HqPortalUiTest.php',
    "#[TestWith(['hq.discounts.index', '/hq/discounts', 'Global Discounts & Promos', 'Holiday Glam 15% Off'])]",
    "#[TestWith(['hq.discounts.index', '/hq/discounts', 'Global Discounts & Promos', 'Global Discounts & Promos'])]"
);
replaceExact(
    'tests/Feature/HqPortalUiTest.php',
    <<<'PHP'
            ->assertSee('HQ Global Scope')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
PHP,
    <<<'PHP'
            ->assertSee('HQ Global Scope')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('Tagum City Center')
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
PHP
);
