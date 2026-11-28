<?php

namespace Tests\Feature\Admin;

use App\Models\ShopCategory;
use App\Models\ShopProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminShopHardwareTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_render_hardware_products_with_edit_payload(): void
    {
        $admin = $this->createSoftwareAdmin();
        $product = $this->createHardwareProduct();

        $response = $this->actingAs($admin)->get(route('admin.shop.hardware.index'));

        $response->assertOk();
        $response->assertSee('Hardware');
        $response->assertSee('Desk Scanner Pro');
        $response->assertSee('data-edit-product=', false);
        $response->assertSee('data-modal-open="modal-add-category"', false);
        $response->assertSee('data-modal-open="modal-add-product"', false);
        $response->assertSee(route('admin.shop.hardware.products.description.edit', $product), false);
        $response->assertSee('Design details');

        // The CSP has no 'unsafe-inline' for scripts, so inline handlers never run.
        $this->assertDoesNotMatchRegularExpression('/\son(click|submit|change)=/i', $response->getContent());
    }

    public function test_software_admin_can_save_mailcast_rich_product_description(): void
    {
        $admin = $this->createSoftwareAdmin();
        $product = $this->createHardwareProduct();

        $editorState = [
            'provider' => 'mailcast',
            'design' => [
                'schemaVersion' => 1,
                'rows' => [
                    ['id' => 'hero-row'],
                ],
            ],
        ];

        $response = $this->actingAs($admin)
            ->put(route('admin.shop.hardware.products.description.update', $product), [
                'description' => 'Plain fallback details for search and snapshots.',
                'description_html' => '<section><h2>Styled setup guide</h2><p>Includes mounting steps.</p></section>',
                'description_editor_state_json' => json_encode($editorState),
            ]);

        $response
            ->assertRedirect(route('admin.shop.hardware.products.description.edit', $product))
            ->assertSessionHas('success');

        $product->refresh();

        $this->assertSame('Plain fallback details for search and snapshots.', $product->description);
        $this->assertSame(
            '<section><h2>Styled setup guide</h2><p>Includes mounting steps.</p></section>',
            $product->description_html
        );
        $this->assertSame('mailcast', data_get($product->description_editor_state_json, 'provider'));
        $this->assertSame('hero-row', data_get($product->description_editor_state_json, 'design.rows.0.id'));
    }

    public function test_software_admin_can_open_mailcast_product_details_editor(): void
    {
        $admin = $this->createSoftwareAdmin();
        $product = $this->createHardwareProduct();

        $response = $this->actingAs($admin)
            ->get(route('admin.shop.hardware.products.description.edit', $product));

        $response->assertOk();
        $response->assertSee('MailCast Editor');
        $response->assertSee('product-description-mailcast-editor', false);
        $response->assertSee('name="description_editor_state_json"', false);
        $response->assertSee('name="description_html"', false);
    }

    public function test_edit_product_modal_delete_form_is_not_nested_inside_edit_form(): void
    {
        $admin = $this->createSoftwareAdmin();
        $this->createHardwareProduct();

        $response = $this->actingAs($admin)->get(route('admin.shop.hardware.index'));

        $response->assertOk();

        $html = $response->getContent();
        $editFormStart = strpos($html, '<form id="edit-product-form"');
        $deleteFormStart = strpos($html, '<form id="delete-product-form"');
        $editFormEnd = strpos($html, '</form>', $editFormStart);

        $this->assertNotFalse($editFormStart);
        $this->assertNotFalse($deleteFormStart);
        $this->assertNotFalse($editFormEnd);
        $this->assertGreaterThan(
            $editFormEnd,
            $deleteFormStart,
            'The delete product form must be a sibling of the edit product form so browsers keep #delete-product-form in the DOM.'
        );
    }

    public function test_replacing_a_product_image_deletes_the_old_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('shop/products/scanner.jpg', 'old image');

        $admin = $this->createSoftwareAdmin();
        $product = $this->createHardwareProduct();

        $response = $this->actingAs($admin)
            ->put(route('admin.shop.hardware.products.update', $product), [
                'name' => $product->name,
                'shop_category_id' => $product->shop_category_id,
                'price' => '129.99',
                'currency' => 'GBP',
                'sku' => $product->sku,
                'is_active' => '1',
                'is_featured' => '1',
                'image' => UploadedFile::fake()->image('new-scanner.png', 400, 400),
            ]);

        $response->assertRedirect()->assertSessionHas('success');

        $product->refresh();

        $this->assertNotSame('shop/products/scanner.jpg', $product->image_path);
        Storage::disk('public')->assertExists($product->image_path);
        Storage::disk('public')->assertMissing('shop/products/scanner.jpg');
    }

    public function test_saving_a_product_without_a_new_image_keeps_the_existing_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('shop/products/scanner.jpg', 'old image');

        $admin = $this->createSoftwareAdmin();
        $product = $this->createHardwareProduct();

        $this->actingAs($admin)
            ->put(route('admin.shop.hardware.products.update', $product), [
                'name' => 'Desk Scanner Pro 2',
                'price' => '129.99',
                'currency' => 'GBP',
            ])
            ->assertSessionHas('success');

        $this->assertSame('shop/products/scanner.jpg', $product->refresh()->image_path);
        Storage::disk('public')->assertExists('shop/products/scanner.jpg');
    }

    public function test_a_rejected_product_image_is_reported_on_the_page(): void
    {
        Storage::fake('public');

        $admin = $this->createSoftwareAdmin();
        $product = $this->createHardwareProduct();

        $this->actingAs($admin)
            ->from(route('admin.shop.hardware.index'))
            ->followingRedirects()
            ->put(route('admin.shop.hardware.products.update', $product), [
                'name' => $product->name,
                'price' => '129.99',
                'currency' => 'GBP',
                'image' => UploadedFile::fake()->create('scanner.heic', 500, 'image/heic'),
            ])
            ->assertOk()
            ->assertSee('The changes were not saved.');

        $this->assertSame('shop/products/scanner.jpg', $product->refresh()->image_path);
    }

    public function test_product_image_previews_do_not_cover_the_file_input(): void
    {
        $admin = $this->createSoftwareAdmin();
        $this->createHardwareProduct();

        $html = $this->actingAs($admin)->get(route('admin.shop.hardware.index'))->getContent();

        // The preview <img>, and the placeholder once it is faded to opacity 0 (which makes it stack
        // like a positioned element), both sit over the invisible file input. Unless the input is
        // raised above them, clicks never reach it and an existing image cannot be replaced.
        $this->assertSame(2, substr_count($html, 'class="absolute inset-0 z-10 cursor-pointer opacity-0" data-image-preview'));
        $this->assertSame(2, substr_count($html, "img.className = 'pointer-events-none absolute inset-0"));
    }

    private function createSoftwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function createHardwareProduct(): ShopProduct
    {
        $category = ShopCategory::create([
            'name' => 'Barcode Scanners',
            'description' => 'Checkout and check-in hardware',
            'color' => '#2563eb',
            'display_order' => 1,
            'is_active' => true,
        ]);

        return ShopProduct::create([
            'shop_category_id' => $category->id,
            'name' => 'Desk Scanner Pro',
            'description' => 'A reliable scanner for reception desks.',
            'short_description' => 'Fast USB barcode scanner',
            'price' => 129.99,
            'currency' => 'GBP',
            'sku' => 'SCAN-PRO',
            'image_path' => 'shop/products/scanner.jpg',
            'is_active' => true,
            'is_featured' => true,
            'display_order' => 1,
        ]);
    }
}
