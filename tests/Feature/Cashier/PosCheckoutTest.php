<?php

declare(strict_types=1);

namespace Tests\Feature\Cashier;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Enums\TransactionStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Commission;
use App\Models\Discount;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Service;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_checkout_flow_with_discount_bom_boundary_commission_and_idempotency(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 11:00:00', 'Asia/Manila'));

        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $cashier = User::factory()->cashier($branch)->create(['name' => 'Ana Reyes']);
        $techMaria = Technician::factory()->create([
            'branch_id' => $branch->id,
            'name' => 'Maria Santos',
            'commission_rate' => '15.00',
        ]);
        $techJun = Technician::factory()->create([
            'branch_id' => $branch->id,
            'name' => 'Jun Reyes',
            'commission_rate' => '10.00',
        ]);

        $colorTube = Product::create(['name' => 'Hair Color Tube', 'unit' => 'tube']);
        $cuticleOil = Product::create(['name' => 'Cuticle Oil', 'unit' => 'bottle']);

        $hairColor = Service::factory()->create([
            'branch_id' => null,
            'name' => 'Hair Color (Full)',
            'category' => 'Hair',
            'price' => '1800.00',
            'duration_min' => 120,
        ]);
        $hairColor->products()->attach($colorTube->id, ['qty_consumed' => '1.00']);

        $manicure = Service::factory()->create([
            'branch_id' => $branch->id,
            'name' => 'Deluxe Manicure',
            'category' => 'Nail',
            'price' => '200.00',
            'duration_min' => 45,
        ]);
        $manicure->products()->attach($cuticleOil->id, ['qty_consumed' => '0.25']);

        app(TenantContext::class)->set($branch->id);
        $tubeInventory = BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $colorTube->id,
            'qty_on_hand' => '5.00',
            'low_stock_threshold' => '3.00',
        ]);
        $oilInventory = BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $cuticleOil->id,
            'qty_on_hand' => '10.00',
            'low_stock_threshold' => '2.00',
        ]);

        $promo = Discount::create([
            'branch_id' => null,
            'label' => 'Holiday Glam 10% Off',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Percent,
            'value' => '10.00',
            'is_active' => true,
            'starts_at' => '2026-12-01',
            'ends_at' => '2026-12-31',
        ]);
        app(TenantContext::class)->set(null);

        $payload = [
            'idempotency_key' => 'POS-TCC-20261204-01',
            'discount_id' => $promo->id,
            'cash_tendered' => '4000.00',
            'items' => [
                ['service_id' => $hairColor->id, 'technician_id' => $techMaria->id, 'qty' => 2],
                ['service_id' => $manicure->id, 'technician_id' => $techJun->id, 'qty' => 1],
            ],
        ];

        $response = $this->actingAs($cashier)->postJson(route('cashier.checkout.store'), $payload);

        // Subtotal = 3600 + 200 = 3800.00; 10% discount = 380.00; Total = 3420.00; Change = 580.00
        $response->assertCreated()
            ->assertJson([
                'replayed' => false,
                'receipt' => [
                    'ref' => 'TX-TCC-001',
                    'subtotal' => '₱ 3,800.00',
                    'discount' => '₱ 380.00',
                    'hasDiscount' => true,
                    'total' => '₱ 3,420.00',
                    'tendered' => '₱ 4,000.00',
                    'change' => '₱ 580.00',
                ],
            ]);

        app(TenantContext::class)->set($branch->id);

        // Boundary check: 5.00 - 2.00 = 3.00 (exact low_stock_threshold)
        $tubeInventory->refresh();
        $oilInventory->refresh();
        $this->assertSame('3.00', (string) $tubeInventory->qty_on_hand);
        $this->assertTrue($tubeInventory->isLow());
        $this->assertSame('9.75', (string) $oilInventory->qty_on_hand);
        $this->assertFalse($oilInventory->isLow());

        $this->assertSame(2, InventoryLog::where('reason', 'sale')->count());

        // Commissions: Maria (3600 - 360 = 3240 * 15% = 486.00), Jun (200 - 20 = 180 * 10% = 18.00)
        $this->assertDatabaseHas('commissions', [
            'branch_id' => $branch->id,
            'technician_id' => $techMaria->id,
            'rate' => '15.00',
            'amount' => '486.00',
            'is_paid' => false,
        ]);
        $this->assertDatabaseHas('commissions', [
            'branch_id' => $branch->id,
            'technician_id' => $techJun->id,
            'rate' => '10.00',
            'amount' => '18.00',
            'is_paid' => false,
        ]);

        // Audit log recorded
        $tx = Transaction::firstOrFail();
        $this->assertSame(TransactionStatus::Completed, $tx->status);
        $this->assertDatabaseHas('audit_logs', [
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'action' => 'transaction.completed',
            'subject_type' => 'Transaction',
            'subject_id' => $tx->id,
        ]);

        // Idempotent replay with same key returns 200 without duplicating transaction, stock, or commissions
        $replay = $this->actingAs($cashier)->postJson(route('cashier.checkout.store'), $payload);
        $replay->assertOk()->assertJson(['replayed' => true, 'receipt' => ['ref' => 'TX-TCC-001']]);

        $this->assertSame(1, Transaction::count());
        $this->assertSame(2, Commission::count());
        $this->assertSame('3.00', (string) $tubeInventory->fresh()->qty_on_hand);
        $this->assertSame(1, AuditLog::where('action', 'transaction.completed')->count());

        // Shift transactions page renders the live completed ticket
        $this->actingAs($cashier)
            ->get(route('cashier.transactions.index'))
            ->assertOk()
            ->assertSee('TX-TCC-001')
            ->assertSee('₱ 3,420.00');

        app(TenantContext::class)->set(null);
    }

    public function test_checkout_rolls_back_atomically_when_product_stock_is_insufficient(): void
    {
        $branch = Branch::factory()->create(['code' => 'TCC']);
        $cashier = User::factory()->cashier($branch)->create();
        $tech = Technician::factory()->create(['branch_id' => $branch->id]);

        $cream = Product::create(['name' => 'Rebond Cream', 'unit' => 'jar']);
        $rebond = Service::factory()->create(['branch_id' => null, 'name' => 'Rebond', 'price' => '2500.00']);
        $rebond->products()->attach($cream->id, ['qty_consumed' => '1.00']);

        app(TenantContext::class)->set($branch->id);
        $inventory = BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $cream->id,
            'qty_on_hand' => '1.00',
            'low_stock_threshold' => '2.00',
        ]);
        app(TenantContext::class)->set(null);

        $this->actingAs($cashier)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-STOCK-FAIL',
                'cash_tendered' => '5000.00',
                'items' => [
                    ['service_id' => $rebond->id, 'technician_id' => $tech->id, 'qty' => 2],
                ],
            ])
            ->assertUnprocessable()
            ->assertJson(['code' => 'INSUFFICIENT_STOCK']);

        app(TenantContext::class)->set($branch->id);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, Commission::count());
        $this->assertSame('1.00', (string) $inventory->fresh()->qty_on_hand);
        app(TenantContext::class)->set(null);
    }

    public function test_checkout_rejects_expired_promo_short_cash_and_cross_branch_entities(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 11:00:00', 'Asia/Manila'));

        [$tcc, $apk] = [Branch::factory()->create(['code' => 'TCC']), Branch::factory()->create(['code' => 'APK'])];
        $cashierTcc = User::factory()->cashier($tcc)->create();
        $managerTcc = User::factory()->manager($tcc)->create();

        $techTcc = Technician::factory()->create(['branch_id' => $tcc->id]);
        $techApk = Technician::factory()->create(['branch_id' => $apk->id]);

        $globalHaircut = Service::factory()->create(['branch_id' => null, 'name' => 'Haircut', 'price' => '500.00']);
        $apkOnlyService = Service::factory()->create(['branch_id' => $apk->id, 'name' => 'APK Special', 'price' => '900.00']);

        app(TenantContext::class)->set(null);
        $expiredPromo = Discount::create([
            'branch_id' => null,
            'label' => 'Expired October Promo',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Percent,
            'value' => '20.00',
            'is_active' => true,
            'starts_at' => '2026-10-01',
            'ends_at' => '2026-10-15',
        ]);
        $apkDiscount = Discount::create([
            'branch_id' => $apk->id,
            'label' => 'APK Only Promo',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Flat,
            'value' => '100.00',
            'is_active' => true,
        ]);
        app(TenantContext::class)->set(null);

        // 1. Expired promo rejected
        $this->actingAs($cashierTcc)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-EXPIRED-01',
                'discount_id' => $expiredPromo->id,
                'cash_tendered' => '500.00',
                'items' => [['service_id' => $globalHaircut->id, 'technician_id' => $techTcc->id, 'qty' => 1]],
            ])
            ->assertUnprocessable()
            ->assertJson(['code' => 'INVALID_DISCOUNT']);

        // 2. Other branch's discount rejected
        $this->actingAs($cashierTcc)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-XBRANCH-DISC',
                'discount_id' => $apkDiscount->id,
                'cash_tendered' => '500.00',
                'items' => [['service_id' => $globalHaircut->id, 'technician_id' => $techTcc->id, 'qty' => 1]],
            ])
            ->assertUnprocessable()
            ->assertJson(['code' => 'INVALID_DISCOUNT']);

        // 3. Other branch's technician blocked
        $this->actingAs($cashierTcc)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-XBRANCH-TECH',
                'cash_tendered' => '500.00',
                'items' => [['service_id' => $globalHaircut->id, 'technician_id' => $techApk->id, 'qty' => 1]],
            ])
            ->assertForbidden();

        // 4. Other branch's service blocked
        $this->actingAs($cashierTcc)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-XBRANCH-SVC',
                'cash_tendered' => '1000.00',
                'items' => [['service_id' => $apkOnlyService->id, 'technician_id' => $techTcc->id, 'qty' => 1]],
            ])
            ->assertForbidden();

        // 5. Short cash tendered rejected
        $this->actingAs($cashierTcc)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-SHORT-CASH',
                'cash_tendered' => '300.00',
                'items' => [['service_id' => $globalHaircut->id, 'technician_id' => $techTcc->id, 'qty' => 1]],
            ])
            ->assertUnprocessable()
            ->assertJson(['code' => 'INSUFFICIENT_CASH']);

        // 6. Branch manager cannot access cashier checkout endpoint
        $this->actingAs($managerTcc)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'POS-MGR-DENY',
                'cash_tendered' => '500.00',
                'items' => [['service_id' => $globalHaircut->id, 'technician_id' => $techTcc->id, 'qty' => 1]],
            ])
            ->assertForbidden();
    }
}
