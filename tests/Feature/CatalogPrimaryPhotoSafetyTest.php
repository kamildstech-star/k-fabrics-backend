<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\RelationManagers\ImagesRelationManager;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use Filament\Tables\Columns\IconColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogPrimaryPhotoSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_primary_photo_cannot_be_demoted_edited_away_or_deleted_in_filament(): void
    {
        $product = $this->product('active');
        $photo = $this->photo($product, 'cover', primary: true);
        $this->photo($product, 'side');

        $manager = $this->manager($product)->assertTableBulkActionDoesNotExist('delete');
        $this->assertInstanceOf(IconColumn::class, $manager->instance()->getTable()->getColumn('is_primary'));

        $manager->callTableAction('edit', $photo, ['is_primary' => false])->assertHasNoTableActionErrors();
        $this->assertTrue($photo->fresh()->is_primary);
        $this->manager($product)->callTableAction('edit', $photo, ['image_url' => 'https://images.example.test/overwrite.jpg'])
            ->assertHasTableActionErrors(['image_url']);
        $this->manager($product)->callTableAction('edit', $photo, ['alt_text' => ''])
            ->assertHasTableActionErrors(['alt_text']);
        $this->manager($product)->callTableAction('delete', $photo)->assertNotified('Photo not changed');

        $this->assertDatabaseHas('product_images', [
            'id' => $photo->id, 'is_primary' => true, 'image_url' => $photo->image_url, 'alt_text' => $photo->alt_text,
        ]);
        $this->getJson('/api/v1/products/fixture')->assertOk()->assertJsonPath('data.primary_image', $photo->image_url);
    }

    public function test_valid_replacement_becomes_the_only_primary_and_the_old_photo_remains(): void
    {
        $product = $this->product('active');
        $old = $this->photo($product, 'old-cover', primary: true);
        $next = $this->photo($product, 'front-angle', alt: '');

        $this->manager($product)->callTableAction('makePrimary', $next)->assertNotified('Photo not changed');
        $this->assertTrue($old->fresh()->is_primary);
        $this->assertFalse($next->fresh()->is_primary);

        $this->manager($product)->callTableAction('edit', $next, ['alt_text' => 'Front view of the kurti'])
            ->assertHasNoTableActionErrors();
        $this->manager($product)->callTableAction('makePrimary', $next)->assertNotified('Primary photo updated');

        $this->assertFalse($old->fresh()->is_primary);
        $this->assertTrue($next->fresh()->is_primary);
        $this->assertSame(1, $product->images()->where('is_primary', true)->count());
        $this->assertSame(2, $product->images()->count());
        $this->getJson('/api/v1/products/fixture')->assertOk()->assertJsonPath('data.primary_image', $next->image_url);
        $this->manager($product)->callTableAction('delete', $old)->assertNotified('Photo removed');
        $this->assertModelMissing($old);
    }

    public function test_draft_can_save_incomplete_photo_and_promote_or_remove_it(): void
    {
        $product = $this->product('draft');
        $this->manager($product)->callTableAction('create', data: [
            'image_url' => 'https://images.example.test/draft.jpg', 'is_primary' => true,
        ])->assertHasNoTableActionErrors();
        $photo = $product->images()->firstOrFail();
        $this->assertFalse($photo->is_primary);
        $this->assertFalse($photo->hasAltText());

        $this->manager($product)->callTableAction('makePrimary', $photo)->assertNotified('Primary photo updated');
        $this->assertTrue($photo->fresh()->is_primary);
        $this->manager($product)->callTableAction('delete', $photo)->assertNotified('Photo removed');
        $this->assertModelMissing($photo);
    }

    public function test_legacy_fallback_photo_can_be_repaired_without_losing_it(): void
    {
        $product = $this->product('active');
        $fallback = $this->photo($product, 'fallback', alt: '');
        $this->manager($product)->callTableAction('delete', $fallback)->assertNotified('Photo not changed');
        $this->assertModelExists($fallback);
        $this->manager($product)->callTableAction('edit', $fallback, ['alt_text' => 'Existing front view'])
            ->assertHasNoTableActionErrors();
        $this->manager($product)->callTableAction('makePrimary', $fallback)->assertNotified('Primary photo updated');
        $this->assertTrue($fallback->fresh()->is_primary);
    }

    public function test_legacy_duplicate_primary_flags_are_repaired_without_deleting_photos(): void
    {
        $product = $this->product('active');
        $existing = $this->photo($product, 'cover', primary: true);
        $legacy = $this->photo($product, 'legacy');
        DB::table('product_images')->where('id', $legacy->id)->update(['is_primary' => true]);

        $this->manager($product)->callTableAction('makePrimary', $existing)->assertNotified('Primary photo updated');
        $this->assertFalse($legacy->fresh()->is_primary);
        $this->assertSame(2, $product->images()->count());

        $this->expectException(ValidationException::class);
        $existing->fresh()->update(['is_primary' => false]);
    }

    private function product(string $status): Product
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $category = Category::create(['name' => 'Fixture', 'slug' => 'fixture']);

        return Product::create([
            'category_id' => $category->id, 'name' => 'Fixture', 'slug' => 'fixture',
            'fabric_type' => 'Cotton', 'piece_type' => '1-piece', 'base_price' => 1000, 'status' => $status,
        ]);
    }

    private function photo(Product $product, string $stem, bool $primary = false, string $alt = 'Fixture front photo'): ProductImage
    {
        return $product->images()->create([
            'image_url' => "https://images.example.test/{$stem}.jpg", 'alt_text' => $alt, 'is_primary' => $primary,
        ]);
    }

    private function manager(Product $product)
    {
        return Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
    }
}
