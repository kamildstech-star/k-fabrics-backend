<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\VariantsRelationManager;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CatalogPublication;
use App\Services\CatalogVariants;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogAdminSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_draft_checks_readiness_publishes_and_archives_without_deletion(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $category = $this->category();
        Livewire::test(CreateProduct::class)
            ->fillForm($this->attributes($category))
            ->set('data.status', 'active')
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::where('slug', 'fixture-kurti')->firstOrFail();
        $this->assertSame('draft', $product->status);
        $this->getJson('/api/v1/products/fixture-kurti')->assertNotFound();
        Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->assertActionExists('checkReadiness')
            ->assertActionDoesNotExist('delete')
            ->callAction('publish');
        $this->assertSame('draft', $product->fresh()->status);

        $product->images()->create([
            'image_url' => 'https://images.example.test/fixture.jpg', 'alt_text' => 'Front of the fixture kurti', 'is_primary' => true,
        ]);
        $product->variants()->create(['size' => 'S', 'sku' => 'KURTI-S-001', 'stock_quantity' => 3]);
        Livewire::test(EditProduct::class, ['record' => $product->getKey()])->callAction('publish');
        $this->assertSame('active', $product->fresh()->status);
        $this->getJson('/api/v1/products/fixture-kurti')->assertOk();

        Livewire::test(EditProduct::class, ['record' => $product->getKey()])->callAction('archive');
        $this->assertSame('archived', $product->fresh()->status);
        $this->assertCount(1, $product->variants);
        $this->getJson('/api/v1/products/fixture-kurti')->assertNotFound();
    }

    public function test_database_defaults_to_draft_and_no_category_with_products_can_cascade_delete(): void
    {
        $category = $this->category();
        $id = DB::table('products')->insertGetId($this->attributes($category));
        $this->assertSame('draft', Product::findOrFail($id)->status);

        $this->expectException(QueryException::class);
        DB::table('categories')->where('id', $category->getKey())->delete();
    }

    public function test_duplicate_active_options_rejected_on_create_and_reactivation_without_deleting_skus(): void
    {
        $product = $this->product();
        $service = app(CatalogVariants::class);
        $live = $service->save($product, ['sku' => 'KURTI-M-LIVE', 'size' => 'M', 'color' => null, 'is_active' => true]);
        $retired = $service->save($product, ['sku' => 'KURTI-M-OLD', 'size' => 'M', 'color' => '   ', 'is_active' => false]);
        $this->assertNull($retired->color);

        foreach ([
            fn () => $service->save($product, ['sku' => 'KURTI-M-DUP', 'size' => 'M', 'color' => '', 'is_active' => true]),
            fn () => $service->save($product, ['is_active' => true], $retired),
        ] as $newDuplicate) {
            try {
                $newDuplicate();
                $this->fail('An active, identical product option must not be saved.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('color', $error->errors());
            }
        }
        $this->assertFalse($retired->fresh()->is_active);
        $service->save($product, ['is_active' => false], $live);
        $this->assertTrue($service->save($product, ['is_active' => true], $retired)->is_active);
        $this->assertDatabaseHas('product_variants', ['id' => $live->id, 'sku' => $live->sku]);

        $service->save($product, ['sku' => 'KURTI-L-BLUE', 'size' => 'L', 'color' => 'Blue']);
        $this->expectException(ValidationException::class);
        $service->save($product, ['sku' => 'KURTI-L-BLUE-2', 'size' => 'L', 'color' => ' blue ']);
    }

    public function test_filament_variant_create_and_edit_apply_same_duplicate_guard(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $product = $this->product();
        $original = $product->variants()->create(['sku' => 'KURTI-S-BASE', 'size' => 'S']);
        $settings = ['ownerRecord' => $product, 'pageClass' => EditProduct::class];
        Livewire::test(VariantsRelationManager::class, $settings)
            ->callTableAction('create', data: ['sku' => 'KURTI-S-DUP', 'size' => 'S', 'color' => '', 'is_active' => true])
            ->assertHasTableActionErrors(['color']);

        $old = $product->variants()->create(['sku' => 'KURTI-S-OLD', 'size' => 'S', 'is_active' => false]);
        Livewire::test(VariantsRelationManager::class, $settings)
            ->callTableAction('edit', $old, ['is_active' => true])->assertHasTableActionErrors(['color']);
        $this->assertFalse($old->fresh()->is_active);
        Livewire::test(VariantsRelationManager::class, $settings)
            ->callTableAction('edit', $original, ['is_active' => false])->assertHasNoTableActionErrors();
        Livewire::test(VariantsRelationManager::class, $settings)
            ->callTableAction('edit', $old, ['is_active' => true])->assertHasNoTableActionErrors();
        $this->assertTrue($old->fresh()->is_active);
    }

    public function test_admin_stock_action_records_operator_reason_and_rejects_negative_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Stock operator']);
        $this->actingAs($admin);
        $product = $this->product();
        $variant = $product->variants()->create(['sku' => 'KURTI-M-S', 'size' => 'S', 'stock_quantity' => 2]);

        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->assertTableActionDoesNotExist('delete')
            ->assertTableActionExists('stockHistory', record: $variant)
            ->callTableAction('adjustStock', $variant, ['quantity_change' => 3, 'reason' => 'New stock received']);
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertDatabaseHas('catalog_stock_adjustments', [
            'product_variant_id' => $variant->id, 'adjusted_by' => $admin->id,
            'staff_name' => $admin->name, 'quantity_before' => 2, 'quantity_after' => 5,
            'quantity_change' => 3, 'reason' => 'New stock received',
        ]);

        Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callTableAction('adjustStock', $variant, ['quantity_change' => -6, 'reason' => 'Fixture recount']);
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertDatabaseCount('catalog_stock_adjustments', 1);

        $service = app(CatalogVariants::class);
        $service->save($product, ['stock_quantity' => 900], $variant);
        $this->assertSame(5, $variant->fresh()->stock_quantity);
    }

    public function test_category_cannot_hide_live_descendant_or_replace_its_parent_with_a_cycle(): void
    {
        $parent = $this->category();
        $child = $this->category('fixture-child', $parent->id);
        $live = Product::create($this->attributes($child) + ['status' => 'active']);
        try {
            $parent->update(['is_active' => false]);
            $this->fail('An ancestor of a live product must stay active.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('data.is_active', $error->errors());
        }
        $this->assertTrue($parent->fresh()->is_active);
        app(CatalogPublication::class)->archive($live);
        $this->assertTrue($parent->update(['is_active' => false]));

        $this->expectException(ValidationException::class);
        $parent->refresh()->update(['parent_id' => $child->id]);
    }

    public function test_historical_order_item_preserves_variant_identity_and_blocks_hard_deletion(): void
    {
        $product = $this->product();
        $variant = $product->variants()->create(['sku' => 'KURTI-CATALOG-L', 'size' => 'L']);
        $order = Order::create([
            'order_number' => 'KF-CATALOG-0001', 'customer_name' => 'Fixture customer',
            'customer_phone' => '03000001111', 'shipping_address' => 'Fixture address', 'city' => 'Lahore',
            'subtotal' => 900, 'total_amount' => 900,
        ]);
        $order->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id, 'product_name' => $product->name,
            'size' => 'L', 'unit_price' => 900, 'total_price' => 900,
        ]);

        try {
            app(CatalogVariants::class)->save($product, ['size' => 'XL'], $variant);
            $this->fail('Changing a historical order SKU should not be permitted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('sku', $error->errors());
        }
        $this->assertSame('L', $variant->fresh()->size);

        $this->expectException(QueryException::class);
        DB::table('product_variants')->where('id', $variant->id)->delete();
    }

    public function test_existing_duplicate_report_only_observes_legacy_data(): void
    {
        $product = $this->product();
        foreach (['Earlier', 'Later'] as $suffix) {
            DB::table('product_variants')->insert([
                'product_id' => $product->id, 'sku' => 'Legacy-'.$suffix, 'size' => 'XL',
                'color' => $suffix === 'Earlier' ? ' Pink ' : 'pink', 'is_active' => true,
            ]);
        }
        $this->artisan('kf:catalog-check')->expectsOutputToContain('Legacy-Earlier, Legacy-Later')->assertSuccessful();
        $this->assertCount(2, ProductVariant::where('product_id', $product->id)->where('is_active', true)->get());
    }

    private function category(string $slug = 'fixture-catalog', ?int $parent = null): Category
    {
        return Category::create(['name' => 'Fixture collection', 'slug' => $slug, 'parent_id' => $parent, 'is_active' => true]);
    }

    private function product(): Product
    {
        return Product::create($this->attributes($this->category()));
    }

    private function attributes(Category $category): array
    {
        return [
            'name' => 'Fixture kurti', 'slug' => 'fixture-kurti', 'description' => '<p>Light cotton kurti.</p>',
            'fabric_type' => 'Cotton', 'piece_type' => '1-piece', 'base_price' => 900, 'category_id' => $category->id,
        ];
    }
}
