<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\OrderLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutDeliveryExperienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'checkout.cod_mode' => 'manual',
            'checkout.cod_confirmation_hold_hours' => 24,
            'checkout.delivery_cities' => '',
            'checkout.shipping_fee_minor' => 25000,
            'checkout.free_shipping_at_minor' => 500000,
            'checkout.receipt_email_enabled' => false,
            'services.twilio.account_sid' => null,
        ]);
    }

    public function test_delivery_coverage_uses_only_configured_labels_and_validates_new_orders(): void
    {
        $variant = $this->variant();
        $this->getJson('/api/v1/checkout/delivery')
            ->assertOk()
            ->assertJsonPath('data.coverage_mode', 'manual')
            ->assertJsonPath('data.cities', [])
            ->assertJsonPath('data.standard_fee', 250)
            ->assertJsonPath('data.free_shipping_at', 5000);
        $this->place($variant, ['city' => 'Fixture unlisted city'])->assertCreated()
            ->assertJsonPath('data.city', 'Fixture unlisted city');

        config(['checkout.delivery_cities' => ' Fixture City A , شہر آزمائش , fixture CITY A']);
        $this->getJson('/api/v1/checkout/delivery')->assertOk()
            ->assertJsonPath('data.coverage_mode', 'verified_list')
            ->assertJsonCount(2, 'data.cities')
            ->assertJsonPath('data.cities.0', ['id' => 'fixture-city-a', 'label' => 'Fixture City A'])
            ->assertJsonPath('data.cities.1', ['id' => 'شہر-آزمائش', 'label' => 'شہر آزمائش']);

        $this->place($variant, ['city' => 'Unlisted'])->assertUnprocessable()->assertJsonValidationErrors('city')
            ->assertJsonPath('errors.city.0', 'Delivery is not available for this city. Choose a supported city.');
        $this->assertDatabaseCount('orders', 1);

        $key = (string) Str::uuid();
        $accepted = $this->place($variant, ['city' => 'fixture-city-a'], $key)->assertCreated()
            ->assertJsonPath('data.city', 'Fixture City A');

        config(['checkout.delivery_cities' => 'Fixture City B']);
        $this->place($variant, ['city' => 'fixture-city-a'], $key)->assertOk()
            ->assertJsonPath('data.order_number', $accepted->json('data.order_number'))
            ->assertJsonPath('data.city', 'Fixture City A');
        $this->place($variant, ['city' => 'fixture-city-a'])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(3, $variant->fresh()->stock_quantity);
    }

    public function test_urdu_and_arabic_phone_digits_use_the_same_normalized_checkout_and_otp_identity(): void
    {
        config(['checkout.cod_mode' => 'otp']);
        $expected = '030'.str_repeat('0', 8);
        $send = $this->postJson('/api/v1/checkout/send-otp', ['phone' => '۰۳۰۰ ۰۰۰۰۰۰۰'])
            ->assertOk()->assertJsonPath('phone', $expected);
        $verify = $this->postJson('/api/v1/checkout/verify-otp', ['phone' => '+٩٢ ٣٠٠-٠٠٠٠٠٠٠', 'code' => $send->json('debug_code')])
            ->assertOk()->assertJsonPath('phone', $expected);

        $variant = $this->variant();
        $this->place($variant, [
            'customer_phone' => '۰۰۹۲ ۳۰۰ ۰۰۰۰۰۰۰',
            'verification_token' => $verify->json('verification_token'),
        ])->assertCreated()
            ->assertJsonPath('data.customer_phone', $expected);
        $this->assertDatabaseHas('orders', ['customer_phone' => $expected]);
    }

    public function test_private_tracking_and_receipt_keep_deadlines_and_only_safe_cancellation_labels(): void
    {
        $variant = $this->variant();
        $placed = $this->place($variant)->assertCreated();
        $order = Order::query()->findOrFail($placed->json('data.id'));
        $tracking = [
            'order_number' => $order->order_number,
            'tracking_token' => $placed->json('data.tracking_token'),
        ];
        foreach (['track', 'receipt'] as $endpoint) {
            $this->postJson('/api/v1/orders/'.$endpoint, $tracking)->assertOk()
                ->assertJsonPath('data.cod_confirmation_expires_at', $order->cod_confirmation_expires_at?->toISOString())
                ->assertJsonPath('data.cancellation_reason_code', null)
                ->assertHeader('Cache-Control', 'no-store, private');
        }

        $order->update(['cod_confirmation_expires_at' => now()->subMinute()]);
        $this->assertSame(1, app(OrderLifecycle::class)->expireDueUnconfirmedCod());
        foreach (['track', 'receipt'] as $endpoint) {
            $this->postJson('/api/v1/orders/'.$endpoint, $tracking)->assertOk()
                ->assertJsonPath('data.cod_confirmation_expires_at', null)
                ->assertJsonPath('data.cancellation_reason_code', 'cod_confirmation_expired')
                ->assertJsonMissingPath('data.cancelled_reason');
        }

        // Staff notes may contain private operational context. Do not reflect them via
        // tracking, receipts, or exact checkout retries.
        $key = (string) Str::uuid();
        $placed = $this->place($variant, [], $key)->assertCreated();
        $order = Order::query()->findOrFail($placed->json('data.id'));
        $rawNote = 'Private fixture staff note, not for customer display.';
        app(OrderLifecycle::class)->cancel($order, $rawNote, 'staff');
        $tracking = [
            'order_number' => $order->order_number,
            'tracking_token' => $placed->json('data.tracking_token'),
        ];
        foreach (['track', 'receipt'] as $endpoint) {
            $this->postJson('/api/v1/orders/'.$endpoint, $tracking)->assertOk()
                ->assertJsonPath('data.cancellation_reason_code', 'order_cancelled')
                ->assertJsonMissingPath('data.cancelled_reason')
                ->assertDontSee($rawNote);
        }
        $this->place($variant, [], $key)->assertOk()
            ->assertJsonPath('data.cancellation_reason_code', 'order_cancelled')
            ->assertJsonMissingPath('data.cancelled_reason')
            ->assertDontSee($rawNote);
    }

    public function test_tailor_sheet_does_not_infer_a_sample_from_missing_measurements(): void
    {
        $placed = $this->place($this->variant())->assertCreated();
        $order = Order::query()->findOrFail($placed->json('data.id'));
        $booking = $order->stitchingRequests()->create([
            'request_type' => 'standalone_stitching',
            'fabric_delivery_method' => 'courier_by_customer',
            'measurement_method' => 'manual',
            'status' => 'awaiting_fabric',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $route = route('admin.stitching-requests.tailor-sheet', $booking);

        $this->get($route)->assertOk()
            ->assertSee('Measurement method: Recorded measurements')
            ->assertSee('Measurements unavailable.')
            ->assertDontSee('Physical fitting sample required before cutting.')
            ->assertDontSee('rider-collected');

        $booking->update(['measurement_method' => 'sample']);
        $this->get($route)->assertOk()
            ->assertSee('Customer sends by courier')
            ->assertSee('Physical fitting sample required before cutting.')
            ->assertDontSee('Shirt Measurements')
            ->assertDontSee('rider-collected');

        $booking->update(['sample_received_at' => now()]);
        $this->get($route)->assertOk()
            ->assertSee('Physical fitting sample received:')
            ->assertSee('Pakistan time')
            ->assertDontSee('Physical fitting sample required before cutting.');
    }

    private function place(ProductVariant $variant, array $overrides = [], ?string $key = null)
    {
        return $this->postJson('/api/v1/orders', $overrides + [
            'customer_name' => 'Fixture guest',
            'customer_phone' => '030'.str_repeat('0', 8),
            'shipping_address' => 'Fixture delivery address',
            'city' => 'Fixture City',
            'payment_method' => 'cod',
            'items' => [[
                'product_id' => $variant->product_id,
                'variant_id' => $variant->id,
                'quantity' => 1,
            ]],
        ], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function variant(): ProductVariant
    {
        $category = Category::create(['name' => 'Fixture', 'slug' => 'fixture']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Fixture suit', 'slug' => 'fixture-suit',
            'fabric_type' => 'Cotton', 'piece_type' => '1-piece', 'base_price' => '1000.00', 'status' => 'active',
        ]);

        return $product->variants()->create(['size' => 'M', 'sku' => 'FIXTURE-M', 'stock_quantity' => 5, 'is_active' => true]);
    }
}
