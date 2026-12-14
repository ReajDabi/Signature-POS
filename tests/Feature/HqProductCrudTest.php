<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HqProductCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_hq_admin_can_create_update_and_toggle_global_products_with_audit_trail(): void
    {
        $hq = User::factory()->hq()->create();

        $this->actingAs($hq)
            ->post(route('hq.products.store'), [
                'name' => 'Argan Oil Treatment',
                'unit' => 'bottle',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.products.index'))
            ->assertSessionHas('status', 'Argan Oil Treatment added.');

        $product = Product::query()->where('name', 'Argan Oil Treatment')->firstOrFail();
        $this->assertSame('bottle', $product->unit);
        $this->assertNull($product->source_branch_id);
        $this->assertTrue($product->is_active);

        $createdAudit = AuditLog::query()
            ->where('action', 'product.created')
            ->where('subject_id', $product->id)
            ->firstOrFail();
        $this->assertSame('Argan Oil Treatment', $createdAudit->new_value['name']);

        $this->actingAs($hq)
            ->put(route('hq.products.update', $product), [
                'name' => 'Argan Oil Serum 120ml',
                'unit' => 'ml',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.products.index'))
            ->assertSessionHas('status', 'Argan Oil Serum 120ml updated.');

        $product->refresh();
        $this->assertSame('Argan Oil Serum 120ml', $product->name);
        $this->assertSame('ml', $product->unit);

        $this->actingAs($hq)
            ->patch(route('hq.products.toggle', $product))
            ->assertRedirect(route('hq.products.index'))
            ->assertSessionHas('status', 'Argan Oil Serum 120ml deactivated.');

        $product->refresh();
        $this->assertFalse($product->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'product.updated',
            'subject_type' => 'Product',
            'subject_id' => $product->id,
        ]);
    }

    public function test_hq_product_rejects_case_insensitive_duplicates_and_non_hq_users(): void
    {
        $hq = User::factory()->hq()->create();
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();

        Product::create([
            'name' => 'Keratin Mask',
            'unit' => 'jar',
            'is_active' => true,
        ]);

        $this->actingAs($hq)
            ->from(route('hq.products.index'))
            ->post(route('hq.products.store'), [
                'name' => 'keratin mask',
                'unit' => 'jar',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.products.index'))
            ->assertSessionHasErrors('name');

        $this->actingAs($manager)
            ->post(route('hq.products.store'), [
                'name' => 'Unauthorized Product',
                'unit' => 'pcs',
                'is_active' => '1',
            ])
            ->assertForbidden();
    }
}
