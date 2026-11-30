<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StitchingService;
use App\Models\User;
use App\Services\OrderLifecycle;
use App\Services\WhatsAppOrderConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrderFulfillmentSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config([
            'checkout.cod_mode' => 'manual',
            'checkout.cod_confirmation_hold_hours' => 72,
            'checkout.bank_transfer_approved' => true,
            'checkout.bank_transfer_instructions' => 'Test-only fixture instructions.',
        ]);
    }

    public function test_expiry_releases_stock_and_coupon_once_and_protects_all_ineligible_orders(): void
    {
        $variant = $this->variant();
        $coupon = Coupon::create([
            'code' => 'HOLDFIXTURE', 'discount_type' => 'fixed', 'discount_value' => 100,
            'max_uses' => 5, 'is_active' => true,
        ]);
        $old = $this->historicalOrder();
        $eligible = $this->place($variant, ['coupon_code' => $coupon->code]);
        $confirmed = $this->place($variant);
        $partlyPaid = $this->place($variant);
        $bank = $this->place($variant, ['payment_method' => 'bank_transfer']);
        $service = StitchingService::create(['name' => 'Test tailoring', 'base_price' => 1200, 'is_active' => true]);
        $tailored = $this->place(null, [
            'payment_method' => 'bank_transfer',
            'standalone_stitchings' => [['stitching_service_id' => $service->id, 'measurement_method' => 'sample']],
        ]);

        $this->assertTrue($eligible->cod_confirmation_expires_at->equalTo(now()->addHours(72)->startOfSecond()));
        $this->assertNull($old->cod_confirmation_expires_at);
        $this->assertNull($bank->cod_confirmation_expires_at);
        $this->assertNull($tailored->cod_confirmation_expires_at);
        $this->assertSame(16, $variant->fresh()->stock_quantity);
        $this->assertEquals(1, $coupon->fresh()->used_count);

        $lifecycle = app(OrderLifecycle::class);
        $lifecycle->confirm($confirmed, 'manual_call');
        // A preexisting partial receipt from before COD was consignment-based.
        $partlyPaid->payments()->create(['kind' => 'receipt', 'amount_minor' => 5000, 'reference' => 'test-partial', 'received_at' => now()]);
        $partlyPaid->update(['cod_confirmation_expires_at' => null]);
        $this->assertNull($confirmed->fresh()->cod_confirmation_expires_at);
        $this->assertNull($partlyPaid->fresh()->cod_confirmation_expires_at);

        // Also protect a paid order if a deadline somehow remains set.
        $partlyPaid->update(['cod_confirmation_expires_at' => $eligible->cod_confirmation_expires_at]);
        $this->travel(71)->hours();
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 0 unconfirmed COD orders.')->assertSuccessful();

        $this->travel(2)->hours();
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 1 unconfirmed COD orders.')->assertSuccessful();
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 0 unconfirmed COD orders.')->assertSuccessful();

        $this->assertSame('cancelled', $eligible->fresh()->order_status);
        $this->assertSame(OrderLifecycle::COD_EXPIRY_REASON, $eligible->fresh()->cancelled_reason);
        $this->assertSame('confirmed', $confirmed->fresh()->order_status);
        foreach ([$old, $partlyPaid, $bank, $tailored] as $untouched) {
            $this->assertSame('pending', $untouched->fresh()->order_status);
        }
        $this->assertSame(17, $variant->fresh()->stock_quantity);
        $this->assertEquals(0, $coupon->fresh()->used_count);
    }

    public function test_expiry_can_be_paused_and_no_legacy_deadline_is_assigned(): void
    {
        $variant = $this->variant();
        $first = $this->place($variant);
        config(['checkout.cod_confirmation_hold_hours' => 0]);
        $second = $this->place($variant);
        $this->assertNull($second->cod_confirmation_expires_at);
        $this->travel(4)->days();
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 0 unconfirmed COD orders.')->assertSuccessful();
        $this->assertSame('pending', $first->fresh()->order_status);

        config(['checkout.cod_confirmation_hold_hours' => 72]);
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 1 unconfirmed COD orders.')->assertSuccessful();
        $this->assertSame('cancelled', $first->fresh()->order_status);
        $this->assertSame('pending', $second->fresh()->order_status);
    }

    public function test_confirmation_is_open_just_before_the_hold_but_releases_once_at_the_exact_deadline(): void
    {
        $variant = $this->variant();
        $coupon = Coupon::create([
            'code' => 'HOLD-BOUNDARY-FIXTURE', 'discount_type' => 'fixed', 'discount_value' => 100,
            'max_uses' => 5, 'is_active' => true,
        ]);
        $before = $this->place($variant, ['coupon_code' => $coupon->code]);
        $at = $this->place($variant, ['coupon_code' => $coupon->code]);
        $schedulerFirst = $this->place($variant, ['coupon_code' => $coupon->code]);
        $deadline = $at->cod_confirmation_expires_at->copy();
        $flow = app(OrderLifecycle::class);

        $this->travelTo($deadline->copy()->subSecond());
        $this->assertSame('confirmed', $flow->confirm($before, 'manual_call')->order_status);
        $this->assertSame(17, $variant->fresh()->stock_quantity);

        $this->travelTo($deadline);
        $this->assertValidationField('order_status', fn () => $flow->confirm($at, 'manual_call'), OrderLifecycle::COD_EXPIRY_CONFIRMATION_MESSAGE);
        $this->assertSame('cancelled', $at->fresh()->order_status);
        $this->assertSame(OrderLifecycle::COD_EXPIRY_REASON, $at->fresh()->cancelled_reason);
        $this->assertNull($at->fresh()->cod_confirmation_expires_at);
        $this->assertSame(18, $variant->fresh()->stock_quantity);
        $this->assertEquals(2, $coupon->fresh()->used_count);

        // The scheduler can win the other ordering, but cannot release the first hold a second time.
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 1 unconfirmed COD orders.')->assertSuccessful();
        $this->assertValidationField('order_status', fn () => $flow->confirm($at, 'manual_call'), OrderLifecycle::COD_EXPIRY_CONFIRMATION_MESSAGE);
        $this->assertValidationField('order_status', fn () => $flow->confirm($schedulerFirst, 'manual_call'), OrderLifecycle::COD_EXPIRY_CONFIRMATION_MESSAGE);
        $this->assertSame('confirmed', $flow->confirm($before, 'manual_call')->order_status);
        $this->artisan('orders:expire-unconfirmed-cod')
            ->expectsOutput('Released stock for 0 unconfirmed COD orders.')->assertSuccessful();
        $this->assertSame(19, $variant->fresh()->stock_quantity);
        $this->assertEquals(1, $coupon->fresh()->used_count);
    }

    public function test_paused_policy_does_not_block_confirmation_of_a_previously_assigned_hold(): void
    {
        $variant = $this->variant();
        $order = $this->place($variant);
        $this->travelTo($order->cod_confirmation_expires_at->copy()->addSecond());

        config(['checkout.cod_confirmation_hold_hours' => 0]);
        $flow = app(OrderLifecycle::class);
        $this->assertSame(0, $flow->expireDueUnconfirmedCod());
        $this->assertSame('confirmed', $flow->confirm($order, 'manual_call')->order_status);
        $this->assertNull($order->fresh()->cod_confirmation_expires_at);
        config(['checkout.cod_confirmation_hold_hours' => 72]);
        $this->assertSame(0, $flow->expireDueUnconfirmedCod());
        $this->assertSame(19, $variant->fresh()->stock_quantity);
    }

    public function test_confirmation_does_not_expire_orders_excluded_from_the_cod_hold(): void
    {
        $variant = $this->variant();
        $paid = $this->place($variant);
        $bank = $this->place($variant, ['payment_method' => 'bank_transfer']);
        $legacy = $this->historicalOrder();
        $legacyTailoring = $this->place($variant);
        $free = $this->place($variant);
        $deadline = $paid->cod_confirmation_expires_at->copy();
        $legacyTailoring->stitchingRequests()->create([
            'request_type' => 'standalone_stitching', 'measurement_method' => 'sample', 'status' => 'awaiting_fabric',
        ]);
        $free->update(['total_amount' => '0.00']);

        $flow = app(OrderLifecycle::class);
        $paid->payments()->create(['kind' => 'receipt', 'amount_minor' => 5000, 'reference' => 'fixture-prior-partial-receipt', 'received_at' => now()]);
        // Ensure that even a stale deadline cannot cause release for excluded orders.
        $paid->update(['cod_confirmation_expires_at' => $deadline]);
        $bank->update(['cod_confirmation_expires_at' => $deadline]);
        $this->travelTo($deadline);

        $this->assertSame(0, $flow->expireDueUnconfirmedCod());
        $this->assertSame('confirmed', $flow->confirm($legacy, 'manual_call')->order_status);
        $this->assertSame('confirmed', $flow->confirm($paid, 'manual_call')->order_status);
        $this->assertSame('confirmed', $flow->confirm($legacyTailoring, 'manual_call')->order_status);
        $this->assertSame('confirmed', $flow->confirm($free, 'manual_call')->order_status);
        $this->assertValidationField('payment_status', fn () => $flow->confirm($bank, 'advance_paid'));
        $this->assertSame('pending', $bank->fresh()->order_status);
        $this->assertSame(16, $variant->fresh()->stock_quantity);
    }

    public function test_late_verified_whatsapp_confirmation_keeps_expiry_committed_through_the_outer_transaction(): void
    {
        config(['checkout.cod_confirmation_hold_hours' => 1]);
        $variant = $this->variant();
        $order = $this->place($variant);
        $this->travelTo($order->cod_confirmation_expires_at);
        config([
            'services.whatsapp.enabled' => true,
            'services.whatsapp.verify_token' => 'fixture-verify-token',
            'services.whatsapp.app_secret' => 'fixture-app-secret',
            'services.whatsapp.access_token' => 'fixture-access-token',
            'services.whatsapp.phone_number_id' => '123456',
            'services.whatsapp.api_version' => 'v23.0',
            'services.whatsapp.confirmation_template' => 'fixture_order_confirmation',
        ]);

        $body = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [['changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => '123456'],
                    'messages' => [[
                        'type' => 'button',
                        'from' => '92'.substr($order->customer_phone, 1),
                        'button' => ['payload' => app(WhatsAppOrderConfirmation::class)->button($order, 'confirm')],
                    ]],
                ],
            ]]]],
        ], JSON_THROW_ON_ERROR);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'fixture-app-secret'),
        ];

        $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], $headers, $body)->assertNoContent();
        $this->assertSame('cancelled', $order->fresh()->order_status);
        $this->assertSame(OrderLifecycle::COD_EXPIRY_REASON, $order->fresh()->cancelled_reason);
        $this->assertSame(20, $variant->fresh()->stock_quantity);
        $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], $headers, $body)->assertNoContent();
        $this->assertSame(0, app(OrderLifecycle::class)->expireDueUnconfirmedCod());
        $this->assertSame(20, $variant->fresh()->stock_quantity);
    }

    public function test_dispatch_requires_saved_courier_and_consignment_id(): void
    {
        $order = $this->place($this->variant());
        $flow = app(OrderLifecycle::class);
        $flow->confirm($order, 'manual_call');
        $flow->advanceOrder($order, 'packed');

        $this->assertValidationField('courier_name', fn () => $flow->advanceOrder($order, 'shipped'));
        $this->assertValidationField('courier_name', fn () => $flow->updateDetails($order, ['courier_name' => '12345']));
        $flow->updateDetails($order, ['courier_name' => ' TCS Pakistan (Pvt.) Ltd. ']);
        $this->assertValidationField('tracking_number', fn () => $flow->advanceOrder($order, 'shipped'));
        $this->assertValidationField('tracking_number', fn () => $flow->updateDetails($order, ['tracking_number' => 'https://example.test/tracking']));
        $this->assertSame('packed', $order->fresh()->order_status);

        $flow->updateDetails($order, ['tracking_number' => ' PK-12345/7 ', 'order_status' => 'delivered']);
        $saved = $flow->advanceOrder($order, 'shipped');
        $this->assertSame('shipped', $saved->order_status);
        $this->assertSame('TCS Pakistan (Pvt.) Ltd.', $saved->courier_name);
        $this->assertSame('PK-12345/7', $saved->tracking_number);

        $this->assertValidationField('tracking_number', fn () => $flow->updateDetails($saved, ['tracking_number' => null]));
        $this->assertSame('PK-12345/7', $saved->fresh()->tracking_number);
    }

    public function test_courier_returns_only_restock_after_inspection_and_status_is_private_redacted(): void
    {
        $variant = $this->variant();
        $order = $this->place($variant);
        $staff = User::factory()->create(['role' => 'admin']);
        $flow = app(OrderLifecycle::class);
        $flow->confirm($order, 'manual_call', $staff);
        $flow->advanceOrder($order, 'packed', $staff);
        $flow->updateDetails($order, ['courier_name' => 'Test Courier', 'tracking_number' => 'RTO-123'], $staff);
        $flow->advanceOrder($order, 'shipped', $staff);
        $item = $order->items()->firstOrFail();
        $this->assertValidationField('rto_state', fn () => $flow->updateCourierReturn($order, 'inspected', [$item->id => 1], 'Too early', $staff));
        $flow->updateCourierReturn($order, 'in_transit', [], 'Undeliverable fixture', $staff);
        $this->assertValidationField('order_status', fn () => $flow->advanceOrder($order, 'delivered', $staff));
        $flow->updateCourierReturn($order, 'received', [], 'Physical receipt fixture', $staff);
        $this->assertSame(19, $variant->fresh()->stock_quantity);
        $this->assertValidationField('rto_state', fn () => $flow->updateCourierReturn($order, 'inspected', [$item->id => 2], 'Too many', $staff));
        $flow->updateCourierReturn($order, 'inspected', [$item->id => 1], 'Sellable only', $staff);
        $flow->updateCourierReturn($order, 'inspected', [$item->id => 1], 'Test duplicate', $staff);
        $this->assertSame(20, $variant->fresh()->stock_quantity);
        $this->assertSame(3, $order->shipmentEvents()->whereIn('event', ['rto_in_transit', 'rto_received', 'rto_inspected'])->count());
        $this->assertDatabaseCount('catalog_stock_adjustments', 1);
        $this->assertValidationField('amount', fn () => $flow->recordPayment($order, 'receipt', '100.00', 'rto-receipt', now(), $staff, 'batch'));
        $this->postJson('/api/v1/orders/track', [
            'order_number' => $order->order_number,
            'tracking_token' => app(\App\Services\OrderTracking::class)->token($order),
        ])->assertOk()->assertJsonPath('data.rto_state', 'inspected')->assertJsonPath('data.cod_settlement_pending', false)
            ->assertJsonMissingPath('data.shipment_events')->assertDontSee('Sellable only');
    }

    public function test_unsettled_delivery_is_distinct_from_courier_receipt_and_batch_is_consignment_scoped(): void
    {
        $variant = $this->variant();
        $staff = User::factory()->create(['role' => 'admin']);
        $flow = app(OrderLifecycle::class);
        foreach (['SET-123', 'SET-456'] as $consignment) {
            $order = $this->place($variant);
            $total = (string) $order->total_amount;
            $flow->confirm($order, 'manual_call', $staff);
            $flow->advanceOrder($order, 'packed', $staff);
            $flow->updateDetails($order, ['courier_name' => 'Test Courier', 'tracking_number' => $consignment], $staff);
            $flow->advanceOrder($order, 'shipped', $staff);
            $this->assertValidationField('amount', fn () => $flow->recordPayment($order, 'receipt', $total, $consignment.'-payment', now(), $staff, 'Shared batch'));
            $flow->advanceOrder($order, 'delivered', $staff);
            $this->assertSame('pending', $order->fresh()->payment_status);
            $this->assertValidationField('courier_batch_reference', fn () => $flow->recordPayment($order, 'receipt', $total, $consignment.'-payment', now(), $staff));
            $entry = $flow->recordPayment($order, 'receipt', $total, $consignment.'-payment', now(), $staff, 'Shared batch');
            $replayed = $flow->recordPayment($order, 'receipt', $total, $consignment.'-payment', now(), $staff, 'Shared batch');
            $this->assertSame($entry->id, $replayed->id);
            $this->assertSame($consignment, $entry->courier_consignment);
            $this->assertSame('paid', $order->fresh()->payment_status);
            $this->assertValidationField('tracking_number', fn () => $flow->updateDetails($order, ['tracking_number' => 'UNLINKED'], $staff));
        }
        $another = $this->place($variant);
        $flow->confirm($another, 'manual_call', $staff);
        $flow->advanceOrder($another, 'packed', $staff);
        $flow->updateDetails($another, ['courier_name' => 'test courier', 'tracking_number' => 'set-123'], $staff);
        $flow->advanceOrder($another, 'shipped', $staff);
        $flow->advanceOrder($another, 'delivered', $staff);
        $this->assertValidationField('tracking_number', fn () => $flow->recordPayment(
            $another, 'receipt', (string) $another->total_amount, 'different-payment', now(), $staff, 'Shared batch'
        ));
        $this->assertDatabaseCount('order_payments', 2);
    }

    public function test_staff_can_open_pending_cod_work_tab_and_see_a_deadline(): void
    {
        $this->place($this->variant());
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/orders?activeTab=cod_confirmation')
            ->assertOk()->assertSee('COD Needs Confirmation')->assertSee('COD Hold Deadline (PKT)');
    }

    private function assertValidationField(string $field, callable $action, ?string $message = null): void
    {
        try {
            $action();
            $this->fail("Expected validation error for $field.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
            if ($message !== null) {
                $this->assertSame($message, $exception->errors()[$field][0]);
            }
        }
    }

    private function variant(): ProductVariant
    {
        $category = Category::create(['name' => 'Ready to wear', 'slug' => 'ready-'.Str::random(8)]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Test kurta', 'slug' => 'test-kurta-'.Str::random(8),
            'fabric_type' => 'Cotton', 'piece_type' => '1-piece', 'base_price' => 1000, 'status' => 'active',
        ]);

        return $product->variants()->create([
            'size' => 'M', 'sku' => 'TEST-'.Str::random(8), 'stock_quantity' => 20, 'is_active' => true,
        ]);
    }

    private function place(?ProductVariant $variant, array $overrides = []): Order
    {
        $payload = $overrides + [
            'customer_name' => 'Test customer', 'customer_phone' => '03000000000',
            'shipping_address' => 'Test address', 'city' => 'Lahore', 'payment_method' => 'cod',
        ];
        if ($variant) {
            $payload['items'] = [['product_id' => $variant->product_id, 'variant_id' => $variant->id, 'quantity' => 1]];
        }
        $response = $this->postJson('/api/v1/orders', $payload, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        $order = Order::findOrFail($response->json('data.id'));
        $response->assertJsonPath('data.cod_confirmation_expires_at', $order->cod_confirmation_expires_at?->toISOString());

        return $order;
    }

    private function historicalOrder(): Order
    {
        return Order::forceCreate([
            'order_number' => 'KF-HISTORICAL-0001', 'customer_name' => 'Historical customer', 'customer_phone' => '03000000000',
            'shipping_address' => 'Historical address', 'city' => 'Lahore', 'subtotal' => 1000, 'total_amount' => 1250,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'order_status' => 'pending',
            'created_at' => now()->subYear(),
        ]);
    }
}
