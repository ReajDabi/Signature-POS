<?php

declare(strict_types=1);

namespace Tests\Feature\Hq;

use App\Enums\TransactionStatus;
use App\Models\Branch;
use App\Models\Commission;
use App\Models\Service;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\HqDashboardService;
use App\Services\HqReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HqDashboardAndReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_hq_dashboard_returns_only_the_single_top_branch_by_revenue_in_last_7_days(): void
    {
        $hq = User::factory()->hq()->create();
        $tcc = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $apk = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);
        $vsv = Branch::factory()->create(['code' => 'VSV', 'name' => 'Visayan Village']);

        $cashierTcc = User::factory()->cashier($tcc)->create();
        $cashierApk = User::factory()->cashier($apk)->create();
        $cashierVsv = User::factory()->cashier($vsv)->create();

        $now = CarbonImmutable::now('Asia/Manila');

        // APK: ₱3,200.00 within last 7 days (winner)
        $this->seedTransaction($apk, $cashierApk, '3200.00', '0.00', $now->subDays(2));

        // TCC: ₱2,500.00 completed + ₱9,000.00 voided (voided must be ignored)
        $this->seedTransaction($tcc, $cashierTcc, '1500.00', '0.00', $now->subDays(1));
        $this->seedTransaction($tcc, $cashierTcc, '1000.00', '0.00', $now->subDays(3));
        $this->seedTransaction($tcc, $cashierTcc, '9000.00', '0.00', $now->subDays(1), TransactionStatus::Voided);

        // VSV: ₱2,000.00 within 7 days + ₱8,000.00 8 days ago (outside 7-day window)
        $this->seedTransaction($vsv, $cashierVsv, '2000.00', '0.00', $now->subDays(4));
        $this->seedTransaction($vsv, $cashierVsv, '8000.00', '0.00', $now->subDays(8));

        $result = app(HqDashboardService::class)->topBranchLast7Days($now);

        $this->assertNotNull($result['top_branch']);
        $this->assertSame($apk->id, $result['top_branch']['id']);
        $this->assertSame('APK', $result['top_branch']['code']);
        $this->assertSame('3200.00', $result['top_branch']['revenue']);
        $this->assertFalse($result['is_tied']);

        $this->actingAs($hq)
            ->get(route('hq.dashboard'))
            ->assertOk()
            ->assertSee('Top Branch')
            ->assertSee('Apokon')
            ->assertSee('3,200.00')
            ->assertDontSee('Tagum City Center');
    }

    public function test_hq_dashboard_enforces_asia_manila_day_boundaries(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $branchB = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);
        $cashierA = User::factory()->cashier($branchA)->create();
        $cashierB = User::factory()->cashier($branchB)->create();

        // 2026-11-30 01:00 Asia/Manila => 7-day window starts 2026-11-24 00:00:00 Asia/Manila
        $asOf = CarbonImmutable::parse('2026-11-30 01:00:00', 'Asia/Manila');

        // 1 second before Manila window start (2026-11-23 23:59:59 Asia/Manila) -> excluded
        $this->seedTransaction($branchA, $cashierA, '5000.00', '0.00', CarbonImmutable::parse('2026-11-23 23:59:59', 'Asia/Manila'));

        // Exact Manila window start (2026-11-24 00:00:00 Asia/Manila) -> included
        $this->seedTransaction($branchB, $cashierB, '1200.00', '0.00', CarbonImmutable::parse('2026-11-24 00:00:00', 'Asia/Manila'));

        $result = app(HqDashboardService::class)->topBranchLast7Days($asOf);

        $this->assertNotNull($result['top_branch']);
        $this->assertSame('APK', $result['top_branch']['code']);
        $this->assertSame('1200.00', $result['top_branch']['revenue']);
    }

    public function test_hq_dashboard_handles_ties_and_no_sales(): void
    {
        $branchA = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);
        $branchB = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $cashierA = User::factory()->cashier($branchA)->create();
        $cashierB = User::factory()->cashier($branchB)->create();

        $service = app(HqDashboardService::class);
        $now = CarbonImmutable::now('Asia/Manila');

        // 1. No sales yet
        $empty = $service->topBranchLast7Days($now);
        $this->assertNull($empty['top_branch']);
        $this->assertFalse($empty['is_tied']);

        // 2. Tie at ₱4,500.00 (each 1 sale -> deterministic code order picks APK, flags tie)
        $this->seedTransaction($branchB, $cashierB, '4500.00', '0.00', $now->subDay());
        $this->seedTransaction($branchA, $cashierA, '4500.00', '0.00', $now->subDay());

        $tied = $service->topBranchLast7Days($now);
        $this->assertNotNull($tied['top_branch']);
        $this->assertSame('APK', $tied['top_branch']['code']);
        $this->assertTrue($tied['is_tied']);
        $this->assertCount(2, $tied['tied_branches']);
    }

    public function test_hq_reports_returns_all_branch_performance_and_filters_by_branch_with_presets(): void
    {
        $hq = User::factory()->hq()->create();
        $tcc = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $apk = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);

        $cashierTcc = User::factory()->cashier($tcc)->create();
        $cashierApk = User::factory()->cashier($apk)->create();

        $techTcc = Technician::create(['branch_id' => $tcc->id, 'name' => 'Maria Santos', 'commission_rate' => '15.00']);
        $techApk = Technician::create(['branch_id' => $apk->id, 'name' => 'Jun Reyes', 'commission_rate' => '10.00']);

        $serviceHair = Service::create(['branch_id' => null, 'name' => 'Hair Color (Full)', 'category' => 'Hair', 'price' => '1800.00', 'duration_min' => 120]);
        $serviceNail = Service::create(['branch_id' => null, 'name' => 'Gel Polish', 'category' => 'Nail', 'price' => '500.00', 'duration_min' => 60]);

        $asOf = CarbonImmutable::parse('2026-11-26 15:00:00', 'Asia/Manila');
        $this->travelTo($asOf);

        // Today on TCC: ₱1,800 gross, ₱200 discount = ₱1,600 net, commission ₱240.00
        $txTodayTcc = $this->seedTransaction($tcc, $cashierTcc, '1800.00', '200.00', $asOf->subHours(2));
        $itemTodayTcc = TransactionItem::create([
            'transaction_id' => $txTodayTcc->id,
            'branch_id' => $tcc->id,
            'service_id' => $serviceHair->id,
            'technician_id' => $techTcc->id,
            'qty' => 1,
            'unit_price' => '1800.00',
            'line_total' => '1800.00',
        ]);
        Commission::create([
            'branch_id' => $tcc->id,
            'transaction_item_id' => $itemTodayTcc->id,
            'technician_id' => $techTcc->id,
            'rate' => '15.00',
            'amount' => '240.00',
            'is_paid' => false,
        ]);

        // 4 days ago on TCC (inside 7d & mtd): ₱500 net, commission ₱75.00
        $txWeekTcc = $this->seedTransaction($tcc, $cashierTcc, '500.00', '0.00', $asOf->subDays(4));
        $itemWeekTcc = TransactionItem::create([
            'transaction_id' => $txWeekTcc->id,
            'branch_id' => $tcc->id,
            'service_id' => $serviceNail->id,
            'technician_id' => $techTcc->id,
            'qty' => 1,
            'unit_price' => '500.00',
            'line_total' => '500.00',
        ]);
        Commission::create([
            'branch_id' => $tcc->id,
            'transaction_item_id' => $itemWeekTcc->id,
            'technician_id' => $techTcc->id,
            'rate' => '15.00',
            'amount' => '75.00',
            'is_paid' => true,
            'paid_at' => $asOf->subDays(2),
        ]);

        // 15 days ago on APK (inside mtd only): ₱1,000 net, commission ₱100.00
        $txMtdApk = $this->seedTransaction($apk, $cashierApk, '1000.00', '0.00', $asOf->subDays(15));
        $itemMtdApk = TransactionItem::create([
            'transaction_id' => $txMtdApk->id,
            'branch_id' => $apk->id,
            'service_id' => $serviceNail->id,
            'technician_id' => $techApk->id,
            'qty' => 2,
            'unit_price' => '500.00',
            'line_total' => '1000.00',
        ]);
        Commission::create([
            'branch_id' => $apk->id,
            'transaction_item_id' => $itemMtdApk->id,
            'technician_id' => $techApk->id,
            'rate' => '10.00',
            'amount' => '100.00',
            'is_paid' => false,
        ]);

        $reportService = app(HqReportService::class);

        // 1. All branches MTD
        $allMtd = $reportService->build(['preset' => 'mtd'], $asOf);
        $this->assertSame('3300.00', $allMtd['kpis']['gross']);
        $this->assertSame('200.00', $allMtd['kpis']['discounts']);
        $this->assertSame('3100.00', $allMtd['kpis']['net']);
        $this->assertSame('415.00', $allMtd['kpis']['commissions']);
        $this->assertCount(2, $allMtd['branch_performance']);

        // 2. Single branch (TCC) with Today preset
        $tccToday = $reportService->build(['branch_id' => $tcc->id, 'preset' => 'today'], $asOf);
        $this->assertSame('1600.00', $tccToday['kpis']['net']);
        $this->assertSame('240.00', $tccToday['kpis']['commissions']);
        $this->assertCount(1, $tccToday['branch_performance']);
        $this->assertSame('TCC', $tccToday['branch_performance'][0]['code']);

        // 3. Single branch (TCC) with 7 Days preset
        $tccWeek = $reportService->build(['branch_id' => $tcc->id, 'preset' => 'week'], $asOf);
        $this->assertSame('2100.00', $tccWeek['kpis']['net']);
        $this->assertSame('315.00', $tccWeek['kpis']['commissions']);

        // 4. HTTP endpoint validation & rendering
        $this->actingAs($hq)
            ->get(route('hq.reports.index', ['branch_id' => $tcc->id, 'preset' => 'mtd']))
            ->assertOk()
            ->assertSee('Tagum City Center')
            ->assertSee('Maria Santos (TCC)')
            ->assertDontSee('Jun Reyes (APK)');

        $this->actingAs($hq)
            ->get(route('hq.reports.index', ['branch_id' => 99999]))
            ->assertSessionHasErrors('branch_id');
    }

    public function test_branch_manager_and_cashier_cannot_access_hq_dashboard_or_reports(): void
    {
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();
        $cashier = User::factory()->cashier($branch)->create();

        $this->actingAs($manager)->get(route('hq.dashboard'))->assertForbidden();
        $this->actingAs($manager)->get(route('hq.reports.index'))->assertForbidden();

        $this->actingAs($cashier)->get(route('hq.dashboard'))->assertForbidden();
        $this->actingAs($cashier)->get(route('hq.reports.index'))->assertForbidden();
    }

    private function seedTransaction(
        Branch $branch,
        User $cashier,
        string $subtotal,
        string $discount,
        CarbonImmutable $createdAt,
        TransactionStatus $status = TransactionStatus::Completed,
    ): Transaction {
        $total = bcsub($subtotal, $discount, 2);

        $tx = new Transaction([
            'branch_id' => $branch->id,
            'cashier_id' => $cashier->id,
            'reference' => 'TX-'.strtoupper(Str::random(10)),
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'payment_method' => 'cash',
            'status' => $status,
        ]);
        $tx->created_at = $createdAt;
        $tx->updated_at = $createdAt;
        $tx->save();

        return $tx;
    }
}
