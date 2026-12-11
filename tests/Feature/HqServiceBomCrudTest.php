<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HqServiceBomCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_hq_admin_can_create_update_toggle_and_sync_bom_for_services_with_audit_trail(): void
    {
        $hq = User::factory()->hq()->create();
        $branch = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);

        $cream = Product::create(['name' => 'Keratin Cream', 'unit' => 'jar', 'is_active' => true]);
        $serum = Product::create(['name' => 'Argan Serum', 'unit' => 'bottle', 'is_active' => true]);

        // 1. Create global service
        $this->actingAs($hq)
            ->post(route('hq.services.store'), [
                'name' => 'Brazilian Blowout',
                'category' => 'Hair',
                'price' => '2200',
                'duration_min' => '150',
                'scope' => 'global',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.services.index'))
            ->assertSessionHas('status', 'Brazilian Blowout added.');

        $service = Service::query()->where('name', 'Brazilian Blowout')->firstOrFail();
        $this->assertNull($service->branch_id);
        $this->assertSame('2200.00', $service->price);
        $this->assertSame(150, $service->duration_min);
        $this->assertTrue($service->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'service.created',
            'subject_type' => 'Service',
            'subject_id' => $service->id,
        ]);

        // 2. Sync BOM ingredients into service_products
        $this->actingAs($hq)
            ->put(route('hq.services.bom.update', $service), [
                'items' => [
                    ['product_id' => $cream->id, 'qty_consumed' => '0.5'],
                    ['product_id' => $serum->id, 'qty_consumed' => '0.15'],
                ],
            ])
            ->assertRedirect(route('hq.services.index'))
            ->assertSessionHas('status', 'Updated recipe for Brazilian Blowout.');

        $this->assertDatabaseHas('service_products', [
            'service_id' => $service->id,
            'product_id' => $cream->id,
            'qty_consumed' => '0.50',
        ]);
        $this->assertDatabaseHas('service_products', [
            'service_id' => $service->id,
            'product_id' => $serum->id,
            'qty_consumed' => '0.15',
        ]);

        $bomAudit = AuditLog::query()
            ->where('action', 'service.bom_synced')
            ->where('subject_id', $service->id)
            ->firstOrFail();
        $this->assertSame('0.50 jar', $bomAudit->new_value['Keratin Cream']);
        $this->assertSame('0.15 bottle', $bomAudit->new_value['Argan Serum']);

        // 3. Update service details & move to branch-scoped
        $this->actingAs($hq)
            ->put(route('hq.services.update', $service), [
                'name' => 'Brazilian Blowout Deluxe',
                'category' => 'Hair',
                'price' => '2500.00',
                'duration_min' => '180',
                'scope' => 'branch',
                'branch_id' => $branch->id,
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.services.index'))
            ->assertSessionHas('status', 'Brazilian Blowout Deluxe updated.');

        $service->refresh();
        $this->assertSame($branch->id, $service->branch_id);
        $this->assertSame('2500.00', $service->price);

        // 4. Toggle active -> deactivated
        $this->actingAs($hq)
            ->patch(route('hq.services.toggle', $service))
            ->assertRedirect(route('hq.services.index'))
            ->assertSessionHas('status', 'Brazilian Blowout Deluxe deactivated.');

        $service->refresh();
        $this->assertFalse($service->is_active);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'service.deactivated',
            'subject_id' => $service->id,
        ]);

        // 5. Clear BOM ingredients
        $this->actingAs($hq)
            ->put(route('hq.services.bom.update', $service), [
                'items' => [],
            ])
            ->assertRedirect(route('hq.services.index'));

        $this->assertSame(0, $service->products()->count());
    }

    public function test_hq_service_validates_duplicates_inactive_bom_products_and_non_hq_roles(): void
    {
        $hq = User::factory()->hq()->create();
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();

        $existing = Service::factory()->create([
            'branch_id' => null,
            'name' => 'Signature Facial',
            'category' => 'Facial',
        ]);

        $inactiveProduct = Product::create([
            'name' => 'Discontinued Clay Mask',
            'unit' => 'jar',
            'is_active' => false,
        ]);

        // Duplicate global service name rejected case-insensitively
        $this->actingAs($hq)
            ->from(route('hq.services.index'))
            ->post(route('hq.services.store'), [
                'name' => 'signature facial',
                'category' => 'Facial',
                'price' => '650.00',
                'duration_min' => '60',
                'scope' => 'global',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.services.index'))
            ->assertSessionHasErrors('name');

        // Inactive product rejected in BOM sync
        $this->actingAs($hq)
            ->from(route('hq.services.index'))
            ->put(route('hq.services.bom.update', $existing), [
                'items' => [
                    ['product_id' => $inactiveProduct->id, 'qty_consumed' => '1.00'],
                ],
            ])
            ->assertRedirect(route('hq.services.index'))
            ->assertSessionHasErrors('items.0.product_id');

        // Branch manager cannot create HQ services
        $this->actingAs($manager)
            ->post(route('hq.services.store'), [
                'name' => 'Unauthorized Service',
                'category' => 'Hair',
                'price' => '300.00',
                'duration_min' => '30',
                'scope' => 'global',
                'is_active' => '1',
            ])
            ->assertForbidden();
    }
}
