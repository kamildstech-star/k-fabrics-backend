<?php

namespace Tests\Feature;

use App\Filament\Resources\ReturnCaseResource;
use App\Filament\Resources\ReturnCaseResource\Pages\ListReturnCases;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ReturnCase;
use App\Models\User;
use App\Services\OrderLifecycle;
use App\Services\OrderTracking;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OrderReturnCaseTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST = '/api/v1/orders/returns/request';

    private const STATUS = '/api/v1/orders/returns/status';

    public function test_guest_can_request_once_with_tracking_proof_and_never_receives_internal_details(): void
    {
        $order = $this->makeOrder();
        $proof = ['order_number' => $order->order_number, 'tracking_token' => app(OrderTracking::class)->issue($order)];
        $this->postJson(self::STATUS, $proof)->assertOk()->assertExactJson(['data' => null]);

        $response = $this->postJson(self::REQUEST, $proof + $this->requestBody())
            ->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.type', 'exchange')
            ->assertJsonStructure(['data' => ['reference', 'type', 'status', 'submitted_at', 'updated_at']]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $case = ReturnCase::query()->sole();
        $this->postJson(self::REQUEST, $proof + $this->requestBody())
            ->assertOk()->assertJsonPath('data.reference', $case->reference);
        $this->assertDatabaseCount('return_cases', 1);

        $staff = User::factory()->create(['role' => 'admin']);
        $case->advance('under_review', $staff, 'Internal review note');
        $this->postJson(self::STATUS, $proof)->assertOk()
            ->assertJsonPath('data.status', 'under_review')
            ->assertJsonMissingPath('data.staff_note')
            ->assertJsonMissingPath('data.status_history')
            ->assertJsonMissingPath('data.description')
            ->assertJsonMissingPath('data.id')
            ->assertJsonMissingPath('data.order_id')
            ->assertJsonMissingPath('data.tracking_token');
        $this->assertSame('delivered', $order->fresh()->order_status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_private_proof_or_ownership_is_required_and_undelivered_orders_cannot_submit(): void
    {
        $owner = User::factory()->create();
        $another = User::factory()->create();
        $order = $this->makeOrder($owner, 'shipped');
        $number = ['order_number' => $order->order_number];
        $this->actingAs($another)->postJson(self::STATUS, $number)->assertNotFound();
        $this->postJson(self::REQUEST, $number + ['tracking_token' => str_repeat('0', 64)] + $this->requestBody())->assertNotFound();
        $this->actingAs($owner)->postJson(self::REQUEST, $number + $this->requestBody())->assertConflict();
        $this->assertDatabaseCount('return_cases', 0);

        $order->update(['order_status' => 'delivered']);
        $this->postJson(self::REQUEST, $number + $this->requestBody())->assertCreated();
        $this->postJson(self::STATUS, $number)->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->assertDatabaseCount('return_cases', 1);
    }

    public function test_staff_can_record_review_without_changing_order_or_issuing_payment(): void
    {
        $order = $this->makeOrder();
        $case = ReturnCase::create($this->requestBody() + ['order_id' => $order->id, 'reference' => 'KR-'.Str::ulid()]);
        $customer = User::factory()->create(['role' => 'customer']);
        $admin = User::factory()->create(['role' => 'admin']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->actingAs($customer)->get(ReturnCaseResource::getUrl('index'))->assertForbidden();
        $this->actingAs($admin)->get(ReturnCaseResource::getUrl('index'))->assertOk();
        Livewire::test(ListReturnCases::class)
            ->assertCanSeeTableRecords([$case])
            ->callTableAction('advance', $case, data: ['status' => 'under_review', 'staff_note' => 'Review item condition'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('under_review', $case->fresh()->status);
        $this->assertSame($admin->id, $case->fresh()->handled_by);
        $this->assertSame('submitted', $case->fresh()->status_history[0]['from']);

        $case->advance('approved', $admin, null);
        $case->advance('received', $admin, 'Legacy service case has no garment to receive', ['no_physical_return' => true]);
        $case->advance('inspected', $admin, 'Service reviewed from original order records', ['resolution' => 'no_action']);
        $case->advance('closed', $admin, 'Closed after manual follow-up');
        $this->assertCount(5, $case->fresh()->status_history);
        $this->assertSame('delivered', $order->fresh()->order_status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(0, $order->payments()->count());

        $this->expectException(ValidationException::class);
        $case->advance('under_review', $admin, null);
    }

    public function test_verified_order_options_and_selected_quantity_are_private_and_order_scoped(): void
    {
        $order = $this->makeOrder();
        $item = $this->addItem($order);
        $other = $this->addItem($this->makeOrder());
        $proof = ['order_number' => $order->order_number, 'tracking_token' => app(OrderTracking::class)->issue($order)];
        $options = '/api/v1/orders/returns/options';

        $this->postJson($options, ['order_number' => $order->order_number])->assertNotFound();
        $response = $this->postJson($options, $proof)->assertOk()->assertExactJson(['data' => ['case' => null, 'lines' => [[
            'id' => $item->id, 'name' => $item->product_name, 'size' => 'M', 'color' => 'Blue', 'quantity' => 3,
        ]]]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->postJson(self::REQUEST, $proof + $this->requestBody() + ['lines' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->postJson(self::REQUEST, $proof + $this->requestBody() + ['lines' => [['order_item_id' => $other->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('lines');
        $data = $proof + $this->requestBody() + ['lines' => [['order_item_id' => $item->id, 'quantity' => 4]]];
        $this->postJson(self::REQUEST, $data)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $data['lines'][0]['quantity'] = 1;
        $response = $this->postJson(self::REQUEST, $data)->assertCreated();
        $this->assertDatabaseHas('return_case_lines', ['order_item_id' => $item->id, 'requested_quantity' => 1]);
        $this->postJson(self::REQUEST, $data)->assertOk()->assertJsonPath('data.reference', $response->json('data.reference'));
        $this->postJson($options, $proof)->assertOk()->assertJsonPath('data.lines', [])
            ->assertJsonPath('data.case.reference', $response->json('data.reference'));
    }

    public function test_partial_return_requires_receipt_and_inspection_before_refund_and_stock_restored_once(): void
    {
        $order = $this->makeOrder();
        $order->update(['discount_amount' => 450, 'total_amount' => 4300, 'courier_name' => 'Fixture Courier', 'tracking_number' => 'RETURN-FIXTURE-13']);
        $item = $this->addItem($order);
        $variant = $item->variant;
        $staff = User::factory()->create(['role' => 'admin']);
        $case = ReturnCase::create(['order_id' => $order->id, 'reference' => 'KR-'.Str::ulid(), 'type' => 'return'] + $this->requestBody());
        $line = $case->lines()->create(['order_item_id' => $item->id, 'requested_quantity' => 2]);
        $case->advance('under_review', $staff, null);
        $case->advance('approved', $staff, null);

        $this->assertInvalid(fn () => $case->advance('closed', $staff, 'Cannot skip physical return processing'));
        $this->assertInvalid(fn () => $case->advance('received', $staff, null, ['quantities' => [$line->id => 3]]));
        $case->advance('received', $staff, 'One of two garments received', ['quantities' => [$line->id => 1]]);
        $this->assertSame(3, $variant->fresh()->stock_quantity);
        $this->assertInvalid(fn () => $case->advance('inspected', $staff, 'Verified sellable', [
            'quantities' => [$line->id => 1], 'resolution' => 'refund', 'refund_amount' => '1350.01',
        ]));
        $case->advance('inspected', $staff, 'One garment sellable', [
            'quantities' => [$line->id => 1], 'resolution' => 'refund', 'refund_amount' => '1350.00',
        ]);
        $this->assertSame(4, $variant->fresh()->stock_quantity);
        $this->assertSame(1, $line->fresh()->restocked_quantity);
        $this->assertSame(135000, ReturnCase::refundAuthorizationFor($order));
        $this->assertDatabaseCount('catalog_stock_adjustments', 1);
        $this->assertInvalid(fn () => $case->advance('inspected', $staff, 'Repeat stock adjustment', [
            'quantities' => [$line->id => 1], 'resolution' => 'refund', 'refund_amount' => '1350.00',
        ]));
        $this->assertSame(4, $variant->fresh()->stock_quantity);

        $this->assertInvalid(fn () => $case->advance('closed', $staff, 'No matching refund'));
        $flow = app(OrderLifecycle::class);
        $flow->recordPayment($order, 'receipt', '4300', 'TEST-COD-RECEIPT', now(), $staff, 'TEST-BATCH-1');
        $this->assertInvalid(fn () => $flow->recordPayment($order, 'refund', '1350.01', 'TEST-OVER-REFUND', now(), $staff));
        $flow->recordPayment($order, 'refund', '1350.00', 'TEST-PARTIAL-REFUND', now(), $staff);
        $case->advance('closed', $staff, 'Refund ledger matched');
        $this->assertSame('closed', $case->status);
        $this->assertSame('delivered', $order->fresh()->order_status);
        $this->assertSame(135000, ReturnCase::refundAuthorizationFor($order));

        $this->postJson(self::STATUS, ['order_number' => $order->order_number, 'tracking_token' => app(OrderTracking::class)->issue($order)])
            ->assertOk()->assertJsonPath('data.resolution', 'refund')->assertJsonMissingPath('data.refund_authorized_minor')
            ->assertJsonMissingPath('data.resolution_reference');
    }

    public function test_exchange_requires_actual_dispatch_reference_and_damaged_item_not_restocked(): void
    {
        $order = $this->makeOrder();
        $item = $this->addItem($order);
        $staff = User::factory()->create(['role' => 'admin']);
        $case = ReturnCase::create($this->requestBody() + ['order_id' => $order->id, 'reference' => 'KR-'.Str::ulid()]);
        $line = $case->lines()->create(['order_item_id' => $item->id, 'requested_quantity' => 1]);
        $case->advance('under_review', $staff, null);
        $case->advance('approved', $staff, null);
        $case->advance('received', $staff, null, ['quantities' => [$line->id => 1]]);
        $case->advance('inspected', $staff, 'Damaged; keep out of stock', ['resolution' => 'exchange']);
        $this->assertInvalid(fn () => $case->advance('closed', $staff, null));
        $case->advance('closed', $staff, null, ['resolution_reference' => 'TEST-REPLACEMENT-1']);
        $this->assertSame('TEST-REPLACEMENT-1', $case->resolution_reference);
        $this->assertSame(3, $item->variant->stock_quantity);
        $this->assertDatabaseCount('catalog_stock_adjustments', 0);
    }

    private function assertInvalid(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Workflow should have rejected this operation.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function addItem(Order $order): OrderItem
    {
        $category = Category::create(['name' => 'Test', 'slug' => 'cat-'.Str::random(6)]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Fixture suit', 'slug' => 'suit-'.Str::random(6),
            'fabric_type' => 'cotton', 'piece_type' => '1-piece', 'base_price' => 1500, 'status' => 'active',
        ]);
        $variant = $product->variants()->create([
            'size' => 'M', 'color' => 'Blue', 'sku' => 'TEST-'.Str::random(6),
            'stock_quantity' => 3, 'is_active' => true,
        ]);

        return $order->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id, 'product_name' => 'Fixture suit',
            'size' => 'M', 'color' => 'Blue', 'quantity' => 3, 'reserved_quantity' => 3, 'unit_price' => 1500, 'total_price' => 4500,
        ]);
    }

    private function requestBody(): array
    {
        return ['type' => 'exchange', 'reason' => 'fit', 'description' => 'The test garment needs another size.'];
    }

    private function makeOrder(?User $user = null, string $status = 'delivered'): Order
    {
        return Order::create([
            'order_number' => 'KF-'.Str::ulid(), 'user_id' => $user?->id,
            'customer_name' => 'Test Buyer', 'customer_phone' => '03001111111', 'customer_email' => 'test@example.test',
            'shipping_address' => 'Local test only', 'city' => 'Lahore',
            'subtotal' => 4500, 'shipping_fee' => 250, 'discount_amount' => 0, 'total_amount' => 4750,
            'payment_method' => 'cod', 'payment_status' => 'paid', 'order_status' => $status,
        ]);
    }
}
