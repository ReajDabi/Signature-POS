<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\Discount;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiscountGlobalAndPromoTest extends TestCase
{
    use RefreshDatabase;

    private function actAs(?Branch $branch): void
    {
        app(TenantContext::class)->set($branch?->id);
    }

    public function test_branch_sees_global_and_own_discounts_and_promos_but_not_other_branches(): void
    {
        [$tcc, $apk] = [Branch::factory()->create(['code' => 'TCC']), Branch::factory()->create(['code' => 'APK'])];

        $this->actAs(null);
        $globalDiscount = Discount::create([
            'branch_id' => null,
            'label' => 'Senior Citizen 20%',
            'kind' => DiscountKind::Discount,
            'type' => DiscountType::Percent,
            'value' => '20.00',
            'is_active' => true,
        ]);

        $globalPromo = Discount::create([
            'branch_id' => null,
            'label' => 'Holiday Glam 15% Off',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Percent,
            'value' => '15.00',
            'is_active' => true,
            'starts_at' => '2026-11-25',
            'ends_at' => '2026-12-31',
        ]);

        $tccPromo = Discount::create([
            'branch_id' => $tcc->id,
            'label' => 'TCC Opening ₱100 Off',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Flat,
            'value' => '100.00',
            'is_active' => true,
        ]);

        $apkPromo = Discount::create([
            'branch_id' => $apk->id,
            'label' => 'APK VIP ₱150 Off',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Flat,
            'value' => '150.00',
            'is_active' => true,
        ]);

        // HQ sees all 4
        $this->assertSame(4, Discount::count());
        $this->assertTrue($globalDiscount->isGlobal());
        $this->assertFalse($tccPromo->isGlobal());

        // TCC sees global + TCC only (3 rows; APK promo hidden)
        $this->actAs($tcc);
        $visibleIds = Discount::pluck('id')->all();
        $this->assertCount(3, $visibleIds);
        $this->assertContains($globalDiscount->id, $visibleIds);
        $this->assertContains($globalPromo->id, $visibleIds);
        $this->assertContains($tccPromo->id, $visibleIds);
        $this->assertNotContains($apkPromo->id, $visibleIds);
    }

    public function test_branch_scoped_discount_creation_pins_branch_and_blocks_cross_branch_writes(): void
    {
        [$tcc, $apk] = [Branch::factory()->create(), Branch::factory()->create()];
        $this->actAs($tcc);

        $created = Discount::create([
            'label' => 'Branch Loyalty 10%',
            'type' => DiscountType::Percent,
            'value' => '10.00',
        ]);

        $this->assertSame($tcc->id, $created->branch_id);
        $this->assertSame(DiscountKind::Discount, $created->kind);
        $this->assertTrue($created->is_active);

        $this->expectException(TenantViolationException::class);
        Discount::create([
            'branch_id' => $apk->id,
            'label' => 'Cross Branch Promo',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Flat,
            'value' => '50.00',
        ]);
    }

    public function test_active_on_scope_filters_by_active_flag_and_promo_date_window(): void
    {
        $this->actAs(null);

        $alwaysActive = Discount::create([
            'branch_id' => null,
            'label' => 'PWD 20%',
            'kind' => DiscountKind::Discount,
            'type' => DiscountType::Percent,
            'value' => '20.00',
            'is_active' => true,
        ]);

        $inWindowPromo = Discount::create([
            'branch_id' => null,
            'label' => 'December Promo',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Percent,
            'value' => '15.00',
            'is_active' => true,
            'starts_at' => '2026-12-01',
            'ends_at' => '2026-12-31',
        ]);

        $expiredPromo = Discount::create([
            'branch_id' => null,
            'label' => 'October Flash',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Percent,
            'value' => '25.00',
            'is_active' => true,
            'starts_at' => '2026-10-01',
            'ends_at' => '2026-10-05',
        ]);

        $disabledDiscount = Discount::create([
            'branch_id' => null,
            'label' => 'Disabled Promo',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Flat,
            'value' => '100.00',
            'is_active' => false,
        ]);

        $activeIds = Discount::activeOn(CarbonImmutable::parse('2026-12-15', 'Asia/Manila'))
            ->pluck('id')
            ->all();

        $this->assertEqualsCanonicalizing([$alwaysActive->id, $inWindowPromo->id], $activeIds);
        $this->assertNotContains($expiredPromo->id, $activeIds);
        $this->assertNotContains($disabledDiscount->id, $activeIds);
    }

    public function test_mysql_check_constraints_reject_invalid_kind_or_inverted_promo_dates(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('CHECK constraints are enforced on MySQL.');
        }

        $this->expectException(QueryException::class);

        DB::table('discounts')->insert([
            'branch_id' => null,
            'label' => 'Bad Date Range',
            'kind' => 'promo',
            'type' => 'flat',
            'value' => '100.00',
            'is_active' => true,
            'starts_at' => '2026-12-20',
            'ends_at' => '2026-12-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
