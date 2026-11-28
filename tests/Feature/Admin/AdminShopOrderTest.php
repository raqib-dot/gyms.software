<?php

namespace Tests\Feature\Admin;

use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminShopOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_and_process_hardware_order(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $product = ShopProduct::query()->create([
            'name' => 'Desk Scanner Pro',
            'short_description' => 'Fast USB scanner',
            'price' => 129.99,
            'currency' => 'GBP',
            'sku' => 'SCAN-PRO',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $order = ShopOrder::query()->create([
            'order_number' => 'HW-260425-000020',
            'gym_uuid' => 'gym-admin-order',
            'gym_name' => 'Sach Gym',
            'owner_uuid' => 'owner-admin-order',
            'owner_name' => 'Sach Owner',
            'owner_email' => 'owner@sachgym.test',
            'status' => 'pending',
            'currency' => 'GBP',
            'subtotal' => 259.98,
            'total' => 259.98,
            'customer_note' => 'Please ship this week.',
        ]);
        $order->items()->create([
            'shop_product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'currency' => 'GBP',
            'unit_price' => 129.99,
            'quantity' => 2,
            'line_total' => 259.98,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.shop.orders.index'))
            ->assertOk()
            ->assertSee('HW-260425-000020')
            ->assertSee('Sach Gym')
            ->assertSee('owner@sachgym.test')
            ->assertSee('Desk Scanner Pro')
            ->assertSee('Please ship this week.');

        $this->actingAs($admin)
            ->put("/admin/shop/orders/{$order->id}", [
                'status' => 'completed',
                'admin_note' => 'Packed and dispatched.',
            ])
            ->assertRedirect(route('admin.shop.orders.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('shop_orders', [
            'id' => $order->id,
            'status' => 'completed',
            'admin_note' => 'Packed and dispatched.',
        ]);

        $this->assertNotNull($order->fresh()->completed_at);
    }
}
