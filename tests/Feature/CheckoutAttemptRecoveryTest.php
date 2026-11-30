<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CheckoutAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StitchingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutAttemptRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:3000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config([
            'cors.allowed_origins' => [self::ORIGIN],
            'sanctum.stateful' => ['localhost:3000'],
            'checkout.cod_mode' => 'manual',
            'queue.default' => 'null',
        ]);
        $this->browser('a');
    }

    public function test_same_session_can_recover_a_committed_order_and_discard_cannot_undo_it(): void
    {
        $variant = $this->variant();
        $key = $this->register();
        $this->assertDatabaseCount('checkout_attempts', 1);
        $row = CheckoutAttempt::firstOrFail();
        $this->assertNotSame($key, $row->key_hash);
        $this->assertNotSame(str_repeat('a', 40), $row->owner_hash);
        $this->check('status', $key)->assertOk()->assertExactJson(['data' => null]);

        $body = $this->body($variant);
        $original = $this->submit($key, $body)->assertCreated();
        $this->assertStringContainsString('no-store', $original->headers->get('Cache-Control'));
        $this->assertDatabaseHas('checkout_attempts', ['order_id' => $original->json('data.id'), 'state' => 'placed']);

        foreach (['status', 'discard'] as $action) {
            $result = $this->check($action, $key)->assertOk()
                ->assertJsonPath('data.order_number', $original->json('data.order_number'))
                ->assertJsonPath('data.tracking_token', $original->json('data.tracking_token'))
                ->assertJsonPath('data.receipt.order_number', $original->json('data.order_number'))
                ->assertJsonMissingPath('data.customer_name')
                ->assertJsonMissingPath('data.customer_phone')
                ->assertJsonMissingPath('data.customer_email')
                ->assertJsonMissingPath('data.shipping_address')
                ->assertJsonMissingPath('data.notes')
                ->assertDontSee('Fixture-only address');
            $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $result->headers->get('Cache-Control'));
        }

        $this->submit($key, $body, header: false)->assertOk()->assertJsonPath('data.id', $original->json('data.id'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(1, $variant->fresh()->stock_quantity);
    }

    public function test_foreign_session_missing_first_party_context_and_different_account_cannot_recover_or_create(): void
    {
        $variant = $this->variant();
        $owner = User::factory()->create(['role' => 'customer']);
        $someoneElse = User::factory()->create(['role' => 'customer']);
        $this->actingAs($owner, 'web');
        $key = $this->register();
        $original = $this->submit($key, $this->body($variant))->assertCreated();
        $this->assertDatabaseHas('orders', ['id' => $original->json('data.id'), 'user_id' => $owner->id]);

        $this->browser('b');
        foreach (['status', 'discard'] as $action) {
            $this->check($action, $key)->assertNotFound()->assertDontSee($original->json('data.order_number'));
        }
        $this->submit($key, $this->body($variant), header: false)->assertNotFound();

        $this->browser('a');
        $this->actingAs($someoneElse, 'web');
        $this->check('status', $key)->assertNotFound();
        $this->submit($key, $this->body($variant))->assertNotFound();

        $this->actingAs($owner, 'web');
        $this->withHeader('Origin', 'https://other.example.test');
        $this->postJson('/api/v1/checkout/attempt')->assertNotFound();
        $this->check('status', $key)->assertNotFound();
        $this->submit($key, $this->body($variant), header: false)->assertNotFound();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_discard_blocks_late_submission_even_if_the_attempt_header_is_omitted(): void
    {
        $variant = $this->variant();
        $key = $this->register();
        $this->check('discard', $key)->assertOk()->assertExactJson(['data' => null]);
        $this->check('discard', $key)->assertOk();
        $this->submit($key, $this->body($variant))->assertConflict();
        $this->submit($key, $this->body($variant), header: false)->assertConflict();
        $this->check('status', $key)->assertOk()->assertExactJson(['data' => null]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(2, $variant->fresh()->stock_quantity);

        // Even after metadata is removed, a namespaced key cannot become legacy.
        CheckoutAttempt::query()->delete();
        $this->submit($key, $this->body($variant), header: false)->assertNotFound();
        $legacy = (string) Str::uuid();
        $this->submit($legacy, $this->body($variant), header: false)->assertCreated();
        $this->submit($legacy, $this->body($variant), header: false)->assertOk();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_expired_pending_attempt_can_be_checked_or_discarded_but_cannot_create(): void
    {
        $variant = $this->variant();
        $key = $this->register();
        $this->travel(3)->hours();
        $this->check('status', $key)->assertOk()->assertExactJson(['data' => null]);
        $this->submit($key, $this->body($variant))->assertConflict();
        $this->check('discard', $key)->assertOk()->assertExactJson(['data' => null]);
        $this->assertDatabaseCount('orders', 0);
        $this->travel(24)->hours();
        $this->check('status', $key)->assertConflict();
        $this->check('discard', $key)->assertConflict();
    }

    public function test_recovery_discloses_tailoring_stage_but_not_the_measurement_snapshot(): void
    {
        config([
            'checkout.bank_transfer_approved' => true,
            'checkout.bank_transfer_instructions' => 'Test-only configured payment instructions.',
        ]);
        $service = StitchingService::create(['name' => 'Stitching fixture', 'base_price' => 1200, 'is_active' => true]);
        $order = $this->body(null);
        $order['payment_method'] = 'bank_transfer';
        $order['standalone_stitchings'] = [[
            'stitching_service_id' => $service->id,
            'measurement_method' => 'manual',
            'special_instructions' => 'Fixture-only tailoring details.',
            'measurements' => [
                'unit' => 'inches', 'shirt_length' => 40, 'shoulder' => 14.5, 'chest' => 38,
                'waist' => 33, 'hips' => 40, 'sleeve_length' => 21, 'trouser_length' => 38, 'trouser_waist' => 32,
            ],
        ]];
        $key = $this->register();
        $this->submit($key, $order)->assertCreated()->assertJsonPath('data.stitching_requests.0.measurement.chest', 38);
        $this->travel(3)->hours();
        $this->check('status', $key)->assertOk()
            ->assertJsonPath('data.stitching_requests.0.request_type', 'standalone_stitching')
            ->assertJsonPath('data.stitching_requests.0.measurement_method', 'manual')
            ->assertJsonMissingPath('data.stitching_requests.0.measurement')
            ->assertJsonMissingPath('data.stitching_requests.0.special_instructions')
            ->assertDontSee('Fixture-only tailoring details.');
    }

    private function browser(string $sessionCharacter): void
    {
        $this->withCredentials()->withCookie(config('session.cookie'), str_repeat($sessionCharacter, 40))
            ->withHeader('Origin', self::ORIGIN);
    }

    private function register(): string
    {
        $response = $this->postJson('/api/v1/checkout/attempt')->assertCreated()->assertJsonPath('data', null);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $key = $response->json('attempt_key');
        $this->assertMatchesRegularExpression('/^kfa_[a-f0-9]{48}$/D', $key);

        return $key;
    }

    private function check(string $action, string $key)
    {
        return $this->postJson('/api/v1/checkout/attempt/'.$action, [], ['Idempotency-Key' => $key]);
    }

    private function submit(string $key, array $body, bool $header = true)
    {
        return $this->postJson('/api/v1/orders', $body, [
            'Idempotency-Key' => $key,
            ...($header ? ['X-Checkout-Attempt' => '1'] : []),
        ]);
    }

    private function body(?ProductVariant $variant): array
    {
        return [
            'customer_name' => 'Fixture-only customer', 'customer_phone' => '03000000000',
            'customer_email' => 'attempt@example.test', 'shipping_address' => 'Fixture-only address',
            'city' => 'Lahore', 'payment_method' => 'cod',
            ...($variant ? ['items' => [['product_id' => $variant->product_id, 'variant_id' => $variant->id, 'quantity' => 1]]] : []),
        ];
    }

    private function variant(): ProductVariant
    {
        $category = Category::create(['name' => 'Ready to wear', 'slug' => 'ready-'.Str::random(8)]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Test kurta', 'slug' => 'test-kurta-'.Str::random(8),
            'fabric_type' => 'Cotton', 'piece_type' => '1-piece', 'base_price' => 1000, 'status' => 'active',
        ]);

        return $product->variants()->create([
            'size' => 'M', 'sku' => 'TEST-'.Str::random(8), 'stock_quantity' => 2, 'is_active' => true,
        ]);
    }
}
