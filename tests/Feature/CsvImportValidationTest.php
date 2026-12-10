<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\ImportBatch;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CsvImportValidationTest extends TestCase
{
    use RefreshDatabase;

    private function csvUpload(string $content, string $filename = 'stock-import.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, $content);
    }

    public function test_valid_restock_csv_updates_branch_inventory_logs_movement_and_records_audit(): void
    {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create();

        $cream = Product::create(['name' => 'Rebond Cream', 'unit' => 'jar', 'is_active' => true]);
        $serum = Product::create(['name' => 'Hair Serum 100ml', 'unit' => 'bottle', 'is_active' => true]);

        BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $cream->id,
            'qty_on_hand' => '10.00',
            'low_stock_threshold' => '5.00',
        ]);

        $csv = implode("\n", [
            'product_name,qty',
            'Rebond Cream,5',
            'Hair Serum 100ml,12',
        ]);

        $response = $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload($csv, 'nov-restock.csv'),
            ]);

        $response->assertRedirect(route('manager.imports.index'))
            ->assertSessionHas('status');

        app(TenantContext::class)->set($branch->id);

        $this->assertSame('15.00', (string) BranchInventory::where('product_id', $cream->id)->value('qty_on_hand'));
        $this->assertSame('12.00', (string) BranchInventory::where('product_id', $serum->id)->value('qty_on_hand'));

        $this->assertSame(2, InventoryLog::where('reason', 'import')->count());

        $batch = ImportBatch::firstOrFail();
        $this->assertSame($branch->id, $batch->branch_id);
        $this->assertSame($manager->id, $batch->user_id);
        $this->assertSame(ImportType::Restock, $batch->type);
        $this->assertSame('nov-restock.csv', $batch->filename);
        $this->assertSame(2, $batch->total_rows);
        $this->assertSame(2, $batch->imported);
        $this->assertSame(0, $batch->failed);
        $this->assertSame(ImportStatus::Completed, $batch->status);
        $this->assertSame([], $batch->error_log);

        $audit = AuditLog::where('action', 'import.completed')->first();
        $this->assertNotNull($audit);
        $this->assertSame($branch->id, $audit->branch_id);
        $this->assertSame($manager->id, $audit->user_id);
        $this->assertSame('ImportBatch', $audit->subject_type);
        $this->assertSame($batch->id, $audit->subject_id);
    }

    public function test_unknown_valid_products_in_csv_are_auto_cataloged_with_source_branch_and_stocked(): void
    {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create();

        $csv = implode("\n", [
            'product_name,qty',
            'Cold Brew Hair Mist,9',
        ]);

        $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload($csv, 'branch-new-item.csv'),
            ])
            ->assertRedirect(route('manager.imports.index'))
            ->assertSessionHas('status');

        $product = Product::where('name', 'Cold Brew Hair Mist')->first();
        $this->assertNotNull($product);
        $this->assertSame('pcs', $product->unit);
        $this->assertSame($branch->id, $product->source_branch_id);
        $this->assertTrue($product->is_active);

        app(TenantContext::class)->set($branch->id);

        $this->assertSame('9.00', (string) BranchInventory::where('product_id', $product->id)->value('qty_on_hand'));

        $audit = AuditLog::where('action', 'import.completed')->firstOrFail();
        $this->assertSame(1, $audit->new_value['auto_cataloged'] ?? null);
    }

    public function test_empty_file_and_invalid_headers_are_rejected_before_touching_database(): void
    {
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();

        $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload('', 'empty.csv'),
            ])
            ->assertSessionHasErrors('file');

        $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload("item,amount\nRebond Cream,5\n", 'bad-headers.csv'),
            ])
            ->assertSessionHasErrors('file');

        $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload("product_name,qty\n", 'header-only.csv'),
            ])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, ImportBatch::withoutGlobalScopes()->count());
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->count());
    }

    public function test_garbage_rows_are_flagged_in_error_log_without_corrupting_inventory(): void
    {
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();

        $activeProduct = Product::create(['name' => 'Keratin Mask', 'unit' => 'tub', 'is_active' => true]);
        $inactiveProduct = Product::create(['name' => 'Discontinued Rinse', 'unit' => 'bottle', 'is_active' => false]);
        $productDecimal = Product::create(['name' => 'Silk Leave-In', 'unit' => 'bottle', 'is_active' => true]);
        $productNonNumeric = Product::create(['name' => 'Argan Serum', 'unit' => 'bottle', 'is_active' => true]);
        $productZero = Product::create(['name' => 'Color Developer', 'unit' => 'bottle', 'is_active' => true]);
        $productNegative = Product::create(['name' => 'Hair Tonic', 'unit' => 'bottle', 'is_active' => true]);

        BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $activeProduct->id,
            'qty_on_hand' => '8.00',
            'low_stock_threshold' => '2.00',
        ]);

        $csv = implode("\n", [
            'product_name,qty',
            'Keratin Mask,3',             // Row 2: valid whole integer
            '   ,5',                      // Row 3: missing product_name
            '12345,4',                    // Row 4: purely numeric product_name
            'Discontinued Rinse,2',       // Row 5: inactive product
            'Silk Leave-In,3.50',         // Row 6: decimal qty rejected
            'Argan Serum,abc',            // Row 7: non-numeric qty
            'Color Developer,0',          // Row 8: zero qty
            'Hair Tonic,-5',              // Row 9: negative qty
            '   ',                        // Row 10: blank row
            'Keratin Mask,1,extra_col',   // Row 11: mismatched columns
        ]);

        $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload($csv, 'mixed-batch.csv'),
            ])
            ->assertRedirect(route('manager.imports.index'))
            ->assertSessionHas('import_warning');

        app(TenantContext::class)->set($branch->id);

        // Only Row 2 (+3) should have updated inventory: 8.00 + 3.00 = 11.00
        $this->assertSame('11.00', (string) BranchInventory::where('product_id', $activeProduct->id)->value('qty_on_hand'));
        $this->assertNull(Product::where('name', '12345')->first());
        $this->assertNull(BranchInventory::where('product_id', $inactiveProduct->id)->first());
        $this->assertNull(BranchInventory::where('product_id', $productDecimal->id)->first());
        $this->assertNull(BranchInventory::where('product_id', $productNonNumeric->id)->first());
        $this->assertNull(BranchInventory::where('product_id', $productZero->id)->first());
        $this->assertNull(BranchInventory::where('product_id', $productNegative->id)->first());

        $batch = ImportBatch::firstOrFail();
        $this->assertSame(10, $batch->total_rows);
        $this->assertSame(1, $batch->imported);
        $this->assertSame(9, $batch->failed);
        $this->assertSame(ImportStatus::Failed, $batch->status);

        $errorsByRow = collect($batch->error_log)->keyBy('row');
        $this->assertSame('product_name', $errorsByRow[3]['field']);
        $this->assertSame('product_name', $errorsByRow[4]['field']);
        $this->assertSame('product_name', $errorsByRow[5]['field']);
        $this->assertSame('qty', $errorsByRow[6]['field']);
        $this->assertSame('qty', $errorsByRow[7]['field']);
        $this->assertSame('qty', $errorsByRow[8]['field']);
        $this->assertSame('qty', $errorsByRow[9]['field']);
        $this->assertSame('row', $errorsByRow[10]['field']);
        $this->assertSame('row', $errorsByRow[11]['field']);

        $this->assertDatabaseHas('audit_logs', [
            'branch_id' => $branch->id,
            'action' => 'import.failed',
            'subject_type' => 'ImportBatch',
            'subject_id' => $batch->id,
        ]);
    }

    public function test_within_file_and_database_duplicate_rows_are_rejected(): void
    {
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();

        $existingProduct = Product::create(['name' => 'Developer 20 Vol', 'unit' => 'bottle', 'is_active' => true]);
        $newProduct = Product::create(['name' => 'Argan Oil 50ml', 'unit' => 'bottle', 'is_active' => true]);

        BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $existingProduct->id,
            'qty_on_hand' => '5.00',
            'low_stock_threshold' => '2.00',
        ]);

        // InitialStock should reject existingProduct (DB duplicate) and second row of newProduct (within-file duplicate)
        $csv = implode("\n", [
            'product_name,qty',
            'Developer 20 Vol,10',
            'Argan Oil 50ml,6',
            'argan oil 50ml,4',
        ]);

        $this->actingAs($manager)
            ->post(route('manager.imports.store'), [
                'type' => ImportType::InitialStock->value,
                'file' => $this->csvUpload($csv, 'opening.csv'),
            ])
            ->assertRedirect(route('manager.imports.index'));

        app(TenantContext::class)->set($branch->id);

        // existingProduct remains untouched at 5.00
        $this->assertSame('5.00', (string) BranchInventory::where('product_id', $existingProduct->id)->value('qty_on_hand'));
        // newProduct accepted once at 6.00 (duplicate row 4 rejected)
        $this->assertSame('6.00', (string) BranchInventory::where('product_id', $newProduct->id)->value('qty_on_hand'));

        $batch = ImportBatch::firstOrFail();
        $this->assertSame(3, $batch->total_rows);
        $this->assertSame(1, $batch->imported);
        $this->assertSame(2, $batch->failed);
        $this->assertSame(ImportStatus::Failed, $batch->status);

        $errorsByRow = collect($batch->error_log)->keyBy('row');
        $this->assertStringContainsString('already exists', $errorsByRow[2]['reason']);
        $this->assertStringContainsString('Duplicate', $errorsByRow[4]['reason']);
    }

    public function test_cross_branch_isolation_ignores_submitted_branch_id_and_scopes_history(): void
    {
        [$branchA, $branchB] = [Branch::factory()->create(), Branch::factory()->create()];
        $managerA = User::factory()->manager($branchA)->create();
        $managerB = User::factory()->manager($branchB)->create();

        $product = Product::create(['name' => 'Toner Purple', 'unit' => 'bottle', 'is_active' => true]);

        BranchInventory::create([
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'qty_on_hand' => '20.00',
            'low_stock_threshold' => '5.00',
        ]);

        // Manager A attempts to pass branch_id of Branch B in the payload
        $this->actingAs($managerA)
            ->post(route('manager.imports.store'), [
                'branch_id' => $branchB->id,
                'type' => ImportType::Restock->value,
                'file' => $this->csvUpload("product_name,qty\nToner Purple,7\n", 'branch-a.csv'),
            ])
            ->assertRedirect(route('manager.imports.index'));

        // Branch B inventory is completely untouched
        $this->assertSame('20.00', (string) BranchInventory::withoutGlobalScopes()
            ->where('branch_id', $branchB->id)
            ->where('product_id', $product->id)
            ->value('qty_on_hand'));

        // Branch A received the stock
        $this->assertSame('7.00', (string) BranchInventory::withoutGlobalScopes()
            ->where('branch_id', $branchA->id)
            ->where('product_id', $product->id)
            ->value('qty_on_hand'));

        $this->flushSession();

        // Manager B cannot see Branch A's import batch on the UI
        $this->actingAs($managerB)
            ->get(route('manager.imports.index'))
            ->assertOk()
            ->assertDontSee('branch-a.csv');
    }

    public function test_unauthorized_roles_cannot_access_or_submit_branch_csv_imports(): void
    {
        $branch = Branch::factory()->create();
        $cashier = User::factory()->cashier($branch)->create();
        $hqAdmin = User::factory()->hq()->create();

        $payload = [
            'type' => ImportType::Restock->value,
            'file' => $this->csvUpload("product_name,qty\nTest,1\n"),
        ];

        $this->actingAs($cashier)
            ->get(route('manager.imports.index'))
            ->assertForbidden();

        $this->actingAs($cashier)
            ->post(route('manager.imports.store'), $payload)
            ->assertForbidden();

        $this->actingAs($hqAdmin)
            ->get(route('manager.imports.index'))
            ->assertForbidden();

        $this->actingAs($hqAdmin)
            ->post(route('manager.imports.store'), $payload)
            ->assertForbidden();
    }
}
