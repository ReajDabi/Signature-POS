<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Commission;
use App\Models\Discount;
use App\Models\ImportBatch;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Service;
use App\Models\Technician;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PosCheckoutService;
use App\Services\TransactionVoidService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/** Local/testing demo data only. Populates realistic Wave 2 data across HQ, Manager, and Cashier portals. */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $now = CarbonImmutable::now('Asia/Manila');
        $tenant = app(TenantContext::class);
        $checkoutService = app(PosCheckoutService::class);
        $voidService = app(TransactionVoidService::class);
        $audit = app(AuditLogger::class);

        $hqAdmin = User::create([
            'username' => 'hq.admin',
            'name' => 'HQ Admin',
            'email' => 'hq@signature.test',
            'password' => 'password',
        ]);
        $hqAdmin->assignRole(UserRole::HqAdmin->value);

        // Global Services (HQ-managed)
        $services = collect([
            ['Haircut (Women)', 'Hair', '350.00', 45],
            ['Haircut (Men)', 'Hair', '200.00', 30],
            ['Hair Color (Full)', 'Hair', '1800.00', 120],
            ['Rebond', 'Hair', '2500.00', 180],
            ['Manicure', 'Nail', '250.00', 45],
            ['Pedicure', 'Nail', '300.00', 60],
            ['Gel Polish', 'Nail', '450.00', 60],
            ['Foot Spa', 'Nail', '500.00', 60],
        ])->mapWithKeys(fn (array $s): array => [
            $s[0] => Service::create([
                'branch_id' => null,
                'name' => $s[0],
                'category' => $s[1],
                'price' => $s[2],
                'duration_min' => $s[3],
                'is_active' => true,
            ]),
        ]);

        // Global Products (HQ-managed)
        $products = collect([
            ['Hair Serum 100ml', 'bottle'],
            ['Hair Color Tube', 'tube'],
            ['Cuticle Oil', 'bottle'],
            ['Nail Polish Remover', 'bottle'],
            ['Gel Polish', 'bottle'],
            ['Rebond Cream', 'jar'],
        ])->mapWithKeys(fn (array $p): array => [
            $p[0] => Product::create([
                'name' => $p[0],
                'unit' => $p[1],
                'is_active' => true,
            ]),
        ]);

        // Bill of Materials (service_products)
        $services['Hair Color (Full)']->products()->attach($products['Hair Color Tube']->id, ['qty_consumed' => '1.00']);
        $services['Rebond']->products()->attach($products['Rebond Cream']->id, ['qty_consumed' => '1.00']);
        $services['Manicure']->products()->attach($products['Cuticle Oil']->id, ['qty_consumed' => '0.05']);
        $services['Pedicure']->products()->attach($products['Cuticle Oil']->id, ['qty_consumed' => '0.05']);
        $services['Gel Polish']->products()->attach($products['Gel Polish']->id, ['qty_consumed' => '0.10']);

        // HQ Global Discounts & Active Promo
        $seniorDiscount = Discount::create([
            'branch_id' => null,
            'label' => 'Senior Citizen 20%',
            'kind' => DiscountKind::Discount,
            'type' => DiscountType::Percent,
            'value' => '20.00',
            'is_active' => true,
        ]);

        Discount::create([
            'branch_id' => null,
            'label' => 'PWD 20%',
            'kind' => DiscountKind::Discount,
            'type' => DiscountType::Percent,
            'value' => '20.00',
            'is_active' => true,
        ]);

        $hqPromo = Discount::create([
            'branch_id' => null,
            'label' => 'Holiday Glam 15% Off',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Percent,
            'value' => '15.00',
            'is_active' => true,
            'starts_at' => $now->subDays(7)->toDateString(),
            'ends_at' => $now->addDays(30)->toDateString(),
        ]);

        $branchSpecs = [
            [
                'name' => 'Tagum City Center',
                'code' => 'TCC',
                'slug' => 'center',
                'stock' => [
                    ['Hair Serum 100ml', '24.00', '5.00'],
                    ['Hair Color Tube', '9.00', '10.00'],
                    ['Cuticle Oil', '6.00', '4.00'],
                    ['Nail Polish Remover', '0.00', '3.00'],
                    ['Gel Polish', '28.00', '8.00'],
                    ['Rebond Cream', '3.00', '2.00'],
                ],
            ],
            [
                'name' => 'Apokon',
                'code' => 'APK',
                'slug' => 'apokon',
                'stock' => [
                    ['Hair Serum 100ml', '18.00', '5.00'],
                    ['Hair Color Tube', '22.00', '10.00'],
                    ['Cuticle Oil', '3.00', '4.00'],
                    ['Nail Polish Remover', '9.00', '3.00'],
                    ['Gel Polish', '20.00', '8.00'],
                    ['Rebond Cream', '7.00', '2.00'],
                ],
            ],
            [
                'name' => 'Visayan Village',
                'code' => 'VSV',
                'slug' => 'visayan',
                'stock' => [
                    ['Hair Serum 100ml', '15.00', '5.00'],
                    ['Hair Color Tube', '19.00', '10.00'],
                    ['Cuticle Oil', '14.00', '4.00'],
                    ['Nail Polish Remover', '8.00', '3.00'],
                    ['Gel Polish', '16.00', '8.00'],
                    ['Rebond Cream', '5.00', '2.00'],
                ],
            ],
        ];

        $branchEntities = [];

        foreach ($branchSpecs as $spec) {
            $branch = Branch::create([
                'name' => $spec['name'],
                'code' => $spec['code'],
                'address' => $spec['name'].', Tagum City',
                'is_active' => true,
            ]);

            $manager = User::create([
                'username' => "mgr.{$spec['slug']}",
                'name' => "{$spec['name']} Manager",
                'email' => "manager.{$spec['slug']}@signature.test",
                'password' => 'password',
                'branch_id' => $branch->id,
            ]);
            $manager->assignRole(UserRole::BranchManager->value);

            $cashier = User::create([
                'username' => "cashier.{$spec['slug']}",
                'name' => "{$spec['name']} Cashier",
                'email' => "cashier.{$spec['slug']}@signature.test",
                'password' => 'password',
                'branch_id' => $branch->id,
            ]);
            $cashier->assignRole(UserRole::BranchCashier->value);

            $techs = [];
            foreach ([
                ['Maria Santos', '15.00'],
                ['Jun Reyes', '12.00'],
                ['Ana Dela Cruz', '10.00'],
                ['Liza Mendoza', '10.00'],
            ] as [$techName, $rate]) {
                $techs[$techName] = Technician::create([
                    'branch_id' => $branch->id,
                    'name' => $techName,
                    'commission_rate' => $rate,
                    'is_active' => true,
                ]);
            }

            $branchDiscount = Discount::create([
                'branch_id' => $branch->id,
                'label' => 'Branch Loyalty 10%',
                'kind' => DiscountKind::Discount,
                'type' => DiscountType::Percent,
                'value' => '10.00',
                'is_active' => true,
            ]);

            Discount::create([
                'branch_id' => $branch->id,
                'label' => 'Weekday Treat 100 Off',
                'kind' => DiscountKind::Promo,
                'type' => DiscountType::Flat,
                'value' => '100.00',
                'is_active' => true,
                'starts_at' => $now->subDays(3)->toDateString(),
                'ends_at' => $now->addDays(14)->toDateString(),
            ]);

            $tenant->run($branch->id, function () use ($spec, $products, $branch, $manager): void {
                foreach ($spec['stock'] as [$productName, $qty, $min]) {
                    $product = $products[$productName];
                    BranchInventory::create([
                        'branch_id' => $branch->id,
                        'product_id' => $product->id,
                        'qty_on_hand' => $qty,
                        'low_stock_threshold' => $min,
                    ]);

                    InventoryLog::create([
                        'branch_id' => $branch->id,
                        'product_id' => $product->id,
                        'user_id' => $manager->id,
                        'change_qty' => $qty,
                        'reason' => 'initial_stock',
                    ]);
                }
            });

            $branchEntities[$spec['code']] = [
                'branch' => $branch,
                'manager' => $manager,
                'cashier' => $cashier,
                'techs' => $techs,
                'branchDiscount' => $branchDiscount,
            ];
        }

        // Branch-specific service on Tagum City Center
        Service::create([
            'branch_id' => $branchEntities['TCC']['branch']->id,
            'name' => 'Bridal Hair & Makeup',
            'category' => 'Hair',
            'price' => '3200.00',
            'duration_min' => 150,
            'is_active' => true,
        ]);

        try {
            // Seed multi-day and today transactions across branches using real checkout & void services
            $tcc = $branchEntities['TCC'];
            $apk = $branchEntities['APK'];
            $vsv = $branchEntities['VSV'];

            // 3 days ago: TCC Rebond + Foot Spa (commission settled later)
            Carbon::setTestNow($now->subDays(3)->setTime(14, 15));
            $tenant->run($tcc['branch']->id, function () use ($checkoutService, $tcc, $services): void {
                $checkoutService->checkout($tcc['cashier'], [
                    'idempotency_key' => 'seed-tcc-d3-01',
                    'cash_tendered' => '3000.00',
                    'items' => [
                        ['service_id' => $services['Rebond']->id, 'technician_id' => $tcc['techs']['Maria Santos']->id, 'qty' => 1],
                        ['service_id' => $services['Foot Spa']->id, 'technician_id' => $tcc['techs']['Liza Mendoza']->id, 'qty' => 1],
                    ],
                ]);
            });

            // 2 days ago: APK Hair Color with HQ Promo
            Carbon::setTestNow($now->subDays(2)->setTime(15, 40));
            $tenant->run($apk['branch']->id, function () use ($checkoutService, $apk, $services, $hqPromo): void {
                $checkoutService->checkout($apk['cashier'], [
                    'idempotency_key' => 'seed-apk-d2-01',
                    'discount_id' => $hqPromo->id,
                    'cash_tendered' => '2000.00',
                    'items' => [
                        ['service_id' => $services['Hair Color (Full)']->id, 'technician_id' => $apk['techs']['Maria Santos']->id, 'qty' => 1],
                        ['service_id' => $services['Manicure']->id, 'technician_id' => $apk['techs']['Ana Dela Cruz']->id, 'qty' => 1],
                    ],
                ]);
            });

            // Yesterday: VSV Haircut + Pedicure
            Carbon::setTestNow($now->subDay()->setTime(16, 10));
            $tenant->run($vsv['branch']->id, function () use ($checkoutService, $vsv, $services): void {
                $checkoutService->checkout($vsv['cashier'], [
                    'idempotency_key' => 'seed-vsv-d1-01',
                    'cash_tendered' => '1000.00',
                    'items' => [
                        ['service_id' => $services['Haircut (Women)']->id, 'technician_id' => $vsv['techs']['Jun Reyes']->id, 'qty' => 1],
                        ['service_id' => $services['Pedicure']->id, 'technician_id' => $vsv['techs']['Liza Mendoza']->id, 'qty' => 1],
                    ],
                ]);
            });

            // Today (morning): TCC Hair Color (Full) with Branch Loyalty 10%
            Carbon::setTestNow($now->setTime(9, 45));
            $tenant->run($tcc['branch']->id, function () use ($checkoutService, $tcc, $services): void {
                $checkoutService->checkout($tcc['cashier'], [
                    'idempotency_key' => 'seed-tcc-today-01',
                    'discount_id' => $tcc['branchDiscount']->id,
                    'cash_tendered' => '2000.00',
                    'items' => [
                        ['service_id' => $services['Hair Color (Full)']->id, 'technician_id' => $tcc['techs']['Maria Santos']->id, 'qty' => 1],
                    ],
                ]);
            });

            // Today (10:20 AM): TCC Gel Polish ticket that Manager voids (duplicate entry)
            Carbon::setTestNow($now->setTime(10, 20));
            $tenant->run($tcc['branch']->id, function () use ($checkoutService, $voidService, $tcc, $services): void {
                $voidCandidate = $checkoutService->checkout($tcc['cashier'], [
                    'idempotency_key' => 'seed-tcc-today-void-01',
                    'cash_tendered' => '500.00',
                    'items' => [
                        ['service_id' => $services['Gel Polish']->id, 'technician_id' => $tcc['techs']['Ana Dela Cruz']->id, 'qty' => 1],
                    ],
                ])['transaction'];

                $voidService->void($voidCandidate, $tcc['manager'], 'Duplicate ticket entered by cashier');
            });

            // Today (11:15 AM): TCC Haircut (Women) + Gel Polish with Senior Citizen 20%
            Carbon::setTestNow($now->setTime(11, 15));
            $tenant->run($tcc['branch']->id, function () use ($checkoutService, $tcc, $services, $seniorDiscount): void {
                $checkoutService->checkout($tcc['cashier'], [
                    'idempotency_key' => 'seed-tcc-today-02',
                    'discount_id' => $seniorDiscount->id,
                    'cash_tendered' => '1000.00',
                    'items' => [
                        ['service_id' => $services['Haircut (Women)']->id, 'technician_id' => $tcc['techs']['Jun Reyes']->id, 'qty' => 1],
                        ['service_id' => $services['Gel Polish']->id, 'technician_id' => $tcc['techs']['Ana Dela Cruz']->id, 'qty' => 1],
                    ],
                ]);
            });

            // Mark Liza Mendoza's older commission on TCC as paid for payout history
            Carbon::setTestNow($now->subDay()->setTime(18, 0));
            $tenant->run($tcc['branch']->id, function () use ($tcc, $audit, $now): void {
                $lizaCommission = Commission::query()
                    ->where('technician_id', $tcc['techs']['Liza Mendoza']->id)
                    ->where('is_paid', false)
                    ->first();

                if ($lizaCommission !== null) {
                    $paidAt = $now->subDay()->setTime(18, 0);
                    $lizaCommission->update([
                        'is_paid' => true,
                        'paid_at' => $paidAt,
                    ]);

                    $audit->record(
                        'commission.marked_paid',
                        $lizaCommission,
                        ['is_paid' => false, 'paid_at' => null],
                        ['is_paid' => true, 'paid_at' => $paidAt->toIso8601String(), 'amount' => (string) $lizaCommission->amount],
                        $tcc['branch']->id,
                    );
                }

                ImportBatch::create([
                    'branch_id' => $tcc['branch']->id,
                    'user_id' => $tcc['manager']->id,
                    'type' => ImportType::Restock,
                    'filename' => 'tcc-dec-restock.csv',
                    'total_rows' => 4,
                    'imported' => 4,
                    'failed' => 0,
                    'status' => ImportStatus::Completed,
                    'error_log' => [],
                ]);
            });
        } finally {
            Carbon::setTestNow();
        }
    }
}
