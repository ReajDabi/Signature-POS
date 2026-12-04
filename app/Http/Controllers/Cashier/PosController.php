<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cashier;

use App\Enums\DiscountKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cashier\StoreCheckoutRequest;
use App\Models\BranchInventory;
use App\Models\Discount;
use App\Models\Service;
use App\Models\Technician;
use App\Models\User;
use App\Services\PosCheckoutService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PosController extends Controller
{
    public function __construct(private readonly PosCheckoutService $checkoutService) {}

    public function index(Request $request): View
    {
        /** @var User $cashier */
        $cashier = $request->user();
        $cashier->loadMissing('branch');

        $branchLabel = $cashier->branch
            ? "{$cashier->branch->name} · {$cashier->branch->code}"
            : 'Branch POS';

        $inventories = BranchInventory::with('product')->get()->keyBy('product_id');

        $dbServices = Service::with('products')
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('name')
            ->get()
            ->map(function (Service $service) use ($inventories): array {
                $stockNote = null;
                $stockStatus = 'ok';

                foreach ($service->products as $product) {
                    $inv = $inventories->get($product->id);
                    if ($inv !== null && $inv->isLow()) {
                        $qtyDisplay = rtrim(rtrim((string) $inv->qty_on_hand, '0'), '.');
                        $stockNote = ($qtyDisplay === '' ? '0' : $qtyDisplay).' '.$product->unit.'s left';
                        $stockStatus = 'low';
                        break;
                    }
                }

                return [
                    'id' => $service->id,
                    'name' => $service->name,
                    'category' => $service->category,
                    'price' => (float) $service->price,
                    'duration_min' => $service->duration_min,
                    'stock_note' => $stockNote,
                    'stock_status' => $stockStatus,
                ];
            })
            ->values()
            ->all();

        $dbTechnicians = Technician::where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Technician $tech): array => [
                'id' => $tech->id,
                'name' => $tech->name,
                'rate' => (float) $tech->commission_rate,
            ])
            ->values()
            ->all();

        $now = CarbonImmutable::now('Asia/Manila');
        $dbDiscounts = Discount::activeOn($now)
            ->orderBy('id')
            ->get()
            ->map(function (Discount $d): array {
                $suffix = match (true) {
                    $d->isGlobal() && $d->kind === DiscountKind::Promo => ' (HQ Promo)',
                    ! $d->isGlobal() => ' (Branch)',
                    default => '',
                };

                return [
                    'id' => $d->id,
                    'label' => $d->label.$suffix,
                    'scope' => $d->isGlobal() ? 'global' : 'branch',
                    'type' => $d->type->value,
                    'value' => (float) $d->value,
                ];
            })
            ->values()
            ->all();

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
    }

    public function store(StoreCheckoutRequest $request): JsonResponse
    {
        /** @var User $cashier */
        $cashier = $request->user();
        $result = $this->checkoutService->checkout($cashier, $request->validated());
        $tx = $result['transaction'];

        $formatMoney = static fn (string $amount): string => '₱ '.number_format((float) $amount, 2);

        return response()->json([
            'replayed' => $result['replayed'],
            'receipt' => [
                'id' => $tx->id,
                'ref' => $tx->reference,
                'timestamp' => $tx->created_at?->timezone('Asia/Manila')->format('M d, Y h:i A') ?? now('Asia/Manila')->format('M d, Y h:i A'),
                'cashier' => $tx->cashier?->name ?? $cashier->name,
                'discountLabel' => $tx->appliedDiscount?->label,
                'subtotal' => $formatMoney((string) $tx->subtotal),
                'discount' => $formatMoney((string) $tx->discount),
                'hasDiscount' => Money::compare((string) $tx->discount, '0.00') > 0,
                'total' => $formatMoney((string) $tx->total),
                'tendered' => $formatMoney($result['cash_tendered']),
                'change' => $formatMoney($result['change_due']),
                'items' => $tx->items->map(static fn ($item): array => [
                    'name' => $item->service?->name ?? 'Service',
                    'qty' => $item->qty,
                    'technician' => $item->technician?->name ?? 'Unassigned',
                    'lineTotal' => $formatMoney((string) $item->line_total),
                ])->values()->all(),
            ],
        ], $result['replayed'] ? 200 : 201);
    }
}
