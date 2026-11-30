<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\ProductVariant;
use App\Models\ReturnCase;
use App\Models\StitchingRequest;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OrderLifecycle
{
    public const COURIER_PATTERN = "/^(?=.*\p{L})[\p{L}\p{N}][\p{L}\p{N} .&,'()\/+\-]{1,99}$/uD";

    public const TRACKING_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{2,99}$/D';

    public const COD_EXPIRY_REASON = 'COD confirmation not received before the stock hold expired.';

    public const WHATSAPP_CANCEL_REASON = 'Customer canceled via WhatsApp confirmation';

    public const COD_EXPIRY_CONFIRMATION_MESSAGE = 'This cash-on-delivery hold expired. Ask the customer to place a new order.';

    public function received(Order $order): int
    {
        return (int) $order->payments()->where('kind', 'receipt')->sum('amount_minor')
            - (int) $order->payments()->where('kind', 'refund')->sum('amount_minor');
    }

    public function confirm(Order $order, string $channel, ?User $operator = null): Order
    {
        $confirmed = DB::transaction(function () use ($order, $channel, $operator): ?Order {
            $locked = $this->lock($order);
            if ($locked->order_status === 'confirmed') {
                return $locked;
            }
            if ($locked->order_status === 'cancelled' && $locked->cancelled_reason === self::COD_EXPIRY_REASON) {
                return null;
            }
            if ($locked->order_status !== 'pending') {
                $this->invalid('order_status', 'Only a pending order can be confirmed.');
            }
            // Use the confirmation time under lock, not when the request entered the queue.
            $now = now();
            if ($this->isDueUnconfirmedCod($locked, $now)) {
                $this->cancelAndRelease($locked, self::COD_EXPIRY_REASON);

                return null;
            }
            if ($locked->payment_method === 'bank_transfer'
                && $this->received($locked) < ($locked->advance_due_minor ?: Money::minor($locked->total_amount))) {
                $this->invalid('payment_status', 'Record the verified payment before confirming a bank-transfer order.');
            }
            $locked->update([
                'order_status' => 'confirmed', 'confirmed_at' => $now, 'confirmation_channel' => $channel,
                'cod_confirmation_expires_at' => null,
            ]);

            $this->shipmentEvent($locked, 'order_confirmed', $operator, ['channel' => $channel]);

            return $locked;
        }, 3);

        // The stock release must survive the rejected confirmation. Callers that
        // already hold an outer transaction must handle this error inside that transaction.
        if ($confirmed === null) {
            $this->invalid('order_status', self::COD_EXPIRY_CONFIRMATION_MESSAGE);
        }

        return $confirmed;
    }

    public function cancel(Order $order, string $reason, string $channel, ?User $operator = null): Order
    {
        return DB::transaction(function () use ($order, $reason, $channel, $operator): Order {
            $locked = $this->lock($order);
            if ($locked->order_status === 'cancelled') {
                return $locked;
            }
            if (! in_array($locked->order_status, ['pending', 'confirmed', 'packed'], true)
                || $locked->stitchingRequests()->where('status', '<>', 'awaiting_fabric')->exists()) {
                $this->invalid('order_status', 'This order cannot be automatically cancelled after tailoring or dispatch has started.');
            }
            if ($channel === 'whatsapp_bot' && $locked->order_status !== 'pending') {
                $this->invalid('order_status', 'This order is no longer awaiting WhatsApp confirmation.');
            }

            $cancelled = $this->cancelAndRelease($locked, $reason);
            $this->shipmentEvent($locked, 'order_cancelled', $operator, ['channel' => $channel, 'note' => $reason]);

            return $cancelled;
        }, 3);
    }

    public function expireDueUnconfirmedCod(int $limit = 100): int
    {
        if (! $this->codHoldIsEnabled()) {
            return 0;
        }
        $cutoff = now();
        $candidates = Order::query()->pendingCodConfirmation()
            ->where('payment_status', 'pending')
            ->where('total_amount', '>', 0)
            ->where('cod_confirmation_expires_at', '<=', $cutoff)
            ->whereDoesntHave('payments')
            ->whereDoesntHave('stitchingRequests')
            ->orderBy('cod_confirmation_expires_at')->orderBy('id')
            ->limit(max(1, min(1000, $limit)))->get(['id']);

        $expired = 0;
        foreach ($candidates as $candidate) {
            $released = DB::transaction(function () use ($candidate, $cutoff): bool {
                // Re-evaluate after obtaining the same row lock used by confirmation
                // and payment recording. The list above is only an optimization.
                $locked = Order::query()->lockForUpdate()->find($candidate->id);
                if (! $locked || ! $this->isDueUnconfirmedCod($locked, $cutoff)) {
                    return false;
                }
                $this->cancelAndRelease($locked, self::COD_EXPIRY_REASON);

                return true;
            }, 3);
            $expired += (int) $released;
        }

        return $expired;
    }

    private function codHoldIsEnabled(): bool
    {
        return (int) config('checkout.cod_confirmation_hold_hours') > 0;
    }

    private function isDueUnconfirmedCod(Order $locked, CarbonInterface $cutoff): bool
    {
        return $this->codHoldIsEnabled()
            && $locked->payment_method === 'cod'
            && $locked->payment_status === 'pending'
            && $locked->order_status === 'pending'
            && $locked->confirmed_at === null
            && $locked->confirmation_channel === 'none'
            && Money::minor($locked->total_amount) > 0
            && $locked->cod_confirmation_expires_at?->lte($cutoff)
            && ! $locked->payments()->exists()
            && ! $locked->stitchingRequests()->exists();
    }

    private function cancelAndRelease(Order $locked, string $reason): Order
    {
        $locked->update([
            'order_status' => 'cancelled', 'cancelled_reason' => $reason, 'cod_confirmation_expires_at' => null,
        ]);
        $variants = [];
        foreach ($locked->items as $item) {
            $reserved = $item->reserved_quantity ?? ($item->size === 'Custom' ? 0 : (int) $item->quantity);
            if ($item->variant_id && $reserved > 0) {
                $variants[$item->variant_id] = ($variants[$item->variant_id] ?? 0) + $reserved;
            }
        }
        ksort($variants);
        foreach ($variants as $variantId => $quantity) {
            ProductVariant::whereKey($variantId)->increment('stock_quantity', $quantity);
        }
        if ($locked->coupon_id) {
            Coupon::whereKey($locked->coupon_id)->where('used_count', '>', 0)->decrement('used_count');
        }

        return $locked;
    }

    public function updateDetails(Order $order, array $details, ?User $operator = null): Order
    {
        return DB::transaction(function () use ($order, $details, $operator): Order {
            $locked = $this->lock($order);
            $allowed = Arr::only($details, [
                'customer_name', 'customer_email', 'city', 'shipping_address', 'notes', 'courier_name', 'tracking_number',
            ]);
            $hasShipped = in_array($locked->order_status, ['shipped', 'delivered', 'returned'], true);
            if ($hasShipped) {
                foreach (['customer_name', 'customer_email', 'city', 'shipping_address'] as $field) {
                    if (array_key_exists($field, $allowed) && $allowed[$field] !== $locked->getAttribute($field)) {
                        $this->invalid($field, 'Recipient and address cannot be changed after dispatch.');
                    }
                }
            }
            foreach (['courier_name', 'tracking_number'] as $field) {
                if (! array_key_exists($field, $allowed)) {
                    continue;
                }
                if (is_string($allowed[$field])) {
                    $value = trim($allowed[$field]);
                    $allowed[$field] = $value === '' ? null : $value;
                }
                // Historical orders can retain missing shipment data, but operators
                // cannot clear valid shipment data once an order has been dispatched.
                $previous = $locked->getAttribute($field);
                if ($hasShipped && $allowed[$field] === $previous) {
                    continue;
                }
                if ($hasShipped && ($locked->rto_state !== null
                    || $locked->payments()->whereNotNull('courier_consignment')->exists())) {
                    $this->invalid($field, 'Courier details cannot change after a courier return or recorded settlement.');
                }
                $required = $hasShipped && filled($previous);
                $this->validateShipmentField($field, $allowed[$field], $required);
            }
            $locked->fill($allowed);
            $changed = array_keys($locked->getDirty());
            $locked->save();
            if ($changed !== []) {
                $this->shipmentEvent($locked, 'order_details_updated', $operator, ['fields' => $changed]);
            }

            return $locked;
        }, 3);
    }

    private function validateShipmentField(string $field, mixed $value, bool $required): void
    {
        $pattern = $field === 'courier_name' ? self::COURIER_PATTERN : self::TRACKING_PATTERN;
        $label = $field === 'courier_name' ? 'courier name' : 'tracking number';
        Validator::make([$field => $value], [
            $field => [$required ? 'required' : 'nullable', 'string', 'max:100', 'regex:'.$pattern],
        ], [
            "$field.required" => "Save the $label before dispatch.",
            "$field.regex" => "Enter a valid $label before saving or dispatching.",
        ])->validate();
    }

    public function advanceOrder(Order $order, string $status, ?User $operator = null): Order
    {
        return DB::transaction(function () use ($order, $status, $operator): Order {
            $locked = $this->lock($order);
            if ($locked->order_status === $status) {
                return $locked;
            }
            $allowed = [
                'confirmed' => ['stitching', 'packed'],
                'stitching' => ['packed'],
                'packed' => ['shipped'],
                'shipped' => $locked->rto_state === null ? ['delivered'] : [],
            ];
            if (! in_array($status, $allowed[$locked->order_status] ?? [], true)) {
                $this->invalid('order_status', 'This order cannot move directly to that status.');
            }
            if ($status === 'stitching' && (! $locked->stitchingRequests()->exists()
                || $this->received($locked) < $locked->advance_due_minor)) {
                $this->invalid('order_status', 'Tailoring requires a stitching booking and the verified deposit.');
            }
            if ($status === 'packed' && $locked->stitchingRequests()->where('status', '<>', 'ready')->exists()) {
                $this->invalid('order_status', 'Finish all tailoring bookings before packing.');
            }
            if ($status === 'shipped' && $locked->payment_method === 'bank_transfer'
                && $this->received($locked) < Money::minor($locked->total_amount)) {
                $this->invalid('order_status', 'Record the verified remaining balance before dispatch.');
            }
            if ($status === 'shipped') {
                $this->validateShipmentField('courier_name', $locked->courier_name, true);
                $this->validateShipmentField('tracking_number', $locked->tracking_number, true);
            }
            $previous = $locked->order_status;
            $locked->update(['order_status' => $status]);
            $this->shipmentEvent($locked, 'fulfillment_status_updated', $operator, ['from' => $previous, 'to' => $status]);

            return $locked;
        }, 3);
    }

    public function updateCourierReturn(Order $order, string $next, array $restock, string $note, User $operator): Order
    {
        abort_unless($operator->canManagePayments() || $operator->isFulfillmentStaff(), 403);
        abort_if($next === 'inspected' && ! $operator->canManagePayments(), 403);

        return DB::transaction(function () use ($order, $next, $restock, $note, $operator): Order {
            $locked = $this->lock($order);
            if ($locked->rto_state === $next) {
                return $locked;
            }
            $allowed = match ($locked->rto_state) {
                null => 'in_transit',
                'in_transit' => 'received',
                'received' => 'inspected',
                default => null,
            };
            if ($locked->order_status !== 'shipped' || $allowed !== $next) {
                $this->invalid('rto_state', 'A dispatched, undelivered parcel must be returned, received and inspected in order.');
            }
            if ($locked->payment_method === 'cod' && $this->received($locked) > 0) {
                $this->invalid('rto_state', 'This COD shipment has a recorded receipt. Reconcile the payment before processing a courier return.');
            }
            $note = trim($note);
            if ($note === '' || mb_strlen($note) > 255 || ($next !== 'inspected' && $restock !== [])) {
                $this->invalid('rto_state', 'Record a reason or inspection note up to 255 characters.');
            }
            $byVariant = [];
            $byLine = [];
            foreach ($restock as $lineId => $quantity) {
                $count = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $line = $locked->items()->with('variant')->find($lineId);
                if ($count === false || ! $line || $count > min($line->quantity, $line->reserved_quantity ?? $line->quantity)) {
                    $this->invalid('rto_state', 'Restock quantities cannot exceed the original reserved order line.');
                }
                if ($count === 0) {
                    continue;
                }
                if (! $line->variant || $line->variant->size === 'Custom' || $line->size === 'Custom') {
                    $this->invalid('rto_state', 'Only inspected ready-to-wear stock can be added back.');
                }
                $byLine[$line->id] = $count;
                $byVariant[$line->variant_id] = ($byVariant[$line->variant_id] ?? 0) + $count;
            }
            ksort($byVariant);
            foreach ($byVariant as $variantId => $count) {
                app(CatalogStock::class)->adjust(
                    ProductVariant::query()->findOrFail($variantId), $count, 'Courier return '.$locked->order_number, $operator
                );
            }
            $locked->forceFill(['rto_state' => $next])->save();
            $this->shipmentEvent($locked, 'rto_'.$next, $operator, [
                'note' => $note, 'restocked_by_order_item' => $byLine,
            ]);

            return $locked;
        }, 3);
    }

    private function shipmentEvent(Order $order, string $event, ?User $operator, array $details = []): void
    {
        $order->shipmentEvents()->create(['staff_id' => $operator?->id, 'event' => $event, 'details' => $details]);
    }

    public function updateStitching(StitchingRequest $request, array $details): StitchingRequest
    {
        return DB::transaction(function () use ($request, $details): StitchingRequest {
            $order = Order::query()->lockForUpdate()->findOrFail($request->order_id);
            $locked = StitchingRequest::query()->lockForUpdate()->findOrFail($request->id);
            $status = $details['status'] ?? $locked->status;
            $fabric = array_key_exists('fabric_received_at', $details) ? $details['fabric_received_at'] : $locked->fabric_received_at;
            $sample = array_key_exists('sample_received_at', $details) ? $details['sample_received_at'] : $locked->sample_received_at;
            $stages = ['awaiting_fabric' => 'cutting', 'cutting' => 'stitching', 'stitching' => 'finishing', 'finishing' => 'ready'];
            if ($order->rto_state !== null || in_array($order->order_status, ['cancelled', 'returned'], true)) {
                $this->invalid('status', 'This order is no longer active.');
            }
            if ($locked->measurement_method === 'sample' && $status !== 'awaiting_fabric' && ! $sample) {
                $this->invalid('sample_received_at', 'Record receipt of the sample garments before cutting can begin.');
            }
            if ($locked->status !== $status) {
                if (($stages[$locked->status] ?? null) !== $status) {
                    $this->invalid('status', 'Move the job to its next workshop stage.');
                }
                if (! in_array($order->order_status, ['confirmed', 'stitching'], true)
                    || ! $fabric || $this->received($order) < $order->advance_due_minor) {
                    $this->invalid('status', 'Confirm the order, receive the fabric and verify the deposit before starting workshop work.');
                }
                if ($order->order_status === 'confirmed') {
                    $order->update(['order_status' => 'stitching']);
                }
            }

            $locked->update(array_intersect_key($details, array_flip([
                'status', 'fabric_received_at', 'sample_received_at', 'fabric_delivery_method', 'neck_style', 'sleeve_style', 'trouser_style', 'special_instructions',
            ])));

            return $locked;
        }, 3);
    }

    public function recordPayment(Order $order, string $kind, string $amount, string $reference, CarbonInterface $receivedAt, ?User $operator, ?string $courierBatch = null): OrderPayment
    {
        abort_if($operator !== null && ! $operator->canManagePayments(), 403);

        try {
            return DB::transaction(function () use ($order, $kind, $amount, $reference, $receivedAt, $operator, $courierBatch): OrderPayment {
                $locked = $this->lock($order);
                if (! in_array($kind, ['receipt', 'refund'], true) || ! preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount)) {
                    $this->invalid('amount', 'Enter a valid PKR amount.');
                }
                $amountMinor = Money::minor($amount);
                $reference = trim($reference);
                if ($reference === '' || mb_strlen($reference) > 120) {
                    $this->invalid('reference', 'Provide the payment processor, bank, or manual cash reference.');
                }
                $courierBatch = $courierBatch === null ? null : trim($courierBatch);
                if ($payment = OrderPayment::query()->where('reference', $reference)->first()) {
                    if ((int) $payment->order_id === (int) $locked->id && $payment->amount_minor === $amountMinor && $payment->kind === $kind
                        && $payment->courier_batch_reference === $courierBatch) {
                        return $payment;
                    }
                    $this->invalid('reference', 'That reference is already used by another payment.');
                }
                $gross = (int) $locked->payments()->where('kind', 'receipt')->sum('amount_minor');
                $refunded = (int) $locked->payments()->where('kind', 'refund')->sum('amount_minor');
                $net = $gross - $refunded;
                $total = Money::minor($locked->total_amount);
                $courierSettlement = $kind === 'receipt' && $locked->payment_method === 'cod';
                if ($amountMinor <= 0 || $receivedAt->isFuture()) {
                    $this->invalid('amount', 'Record a positive amount and an actual transaction date.');
                }
                if ($courierSettlement) {
                    if ($locked->order_status !== 'delivered' || $locked->rto_state !== null) {
                        $this->invalid('amount', 'Record COD remittance only for a delivered consignment.');
                    }
                    $this->validateShipmentField('courier_name', $locked->courier_name, true);
                    $this->validateShipmentField('tracking_number', $locked->tracking_number, true);
                    if (! filled($courierBatch) || mb_strlen($courierBatch) > 120) {
                        $this->invalid('courier_batch_reference', 'Enter the courier settlement statement or batch reference.');
                    }
                    $key = hash('sha256', mb_strtolower(trim($locked->courier_name))."\n".strtoupper(trim($locked->tracking_number)));
                    if (Order::query()->where('cod_settlement_key', $key)->whereKeyNot($locked->getKey())->exists()) {
                        $this->invalid('tracking_number', 'This courier consignment was already used to settle another order.');
                    }
                    $locked->forceFill(['cod_settlement_key' => $key])->save();
                } elseif ($courierBatch !== null) {
                    $this->invalid('courier_batch_reference', 'A courier settlement batch applies only to COD receipts.');
                }
                if ($kind === 'receipt' && (in_array($locked->order_status, ['cancelled', 'returned'], true)
                    || $locked->rto_state !== null || $gross + $amountMinor > $total)) {
                    $this->invalid('amount', 'The amount exceeds the balance or the order is no longer payable.');
                }
                if ($kind === 'refund') {
                    $isFullOrderRefund = in_array($locked->order_status, ['cancelled', 'returned'], true) || $locked->rto_state === 'inspected';
                    $authorized = $isFullOrderRefund ? $gross : ReturnCase::refundAuthorizationFor($locked);
                    if ($amountMinor > $net || $refunded + $amountMinor > $authorized) {
                        $this->invalid('amount', 'Record a refund only against verified receipts and an eligible cancellation, inspected courier return or approved customer return.');
                    }
                }
                $payment = $locked->payments()->create([
                    'recorded_by' => $operator?->id, 'kind' => $kind, 'amount_minor' => $amountMinor,
                    'reference' => $reference, 'received_at' => $receivedAt,
                    'courier_name' => $courierSettlement ? $locked->courier_name : null,
                    'courier_consignment' => $courierSettlement ? $locked->tracking_number : null,
                    'courier_batch_reference' => $courierBatch,
                ]);
                $grossAfter = $gross + ($kind === 'receipt' ? $amountMinor : 0);
                $netAfter = $net + ($kind === 'receipt' ? $amountMinor : -$amountMinor);
                $locked->update([
                    'payment_status' => match (true) {
                        $kind === 'refund' && $netAfter === 0 => 'refunded',
                        $grossAfter >= $total => 'paid',
                        default => 'pending',
                    },
                    // Any verified receipt moves the order to staff review rather
                    // than automatic expiry, even if it is only a partial amount.
                    ...($kind === 'receipt' ? ['cod_confirmation_expires_at' => null] : []),
                ]);

                return $payment;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $existing = OrderPayment::query()->where('reference', trim($reference))->first();
            $batch = $courierBatch === null ? null : trim($courierBatch);
            if ($existing
                && (int) $existing->order_id === (int) $order->getKey()
                && $existing->amount_minor === Money::minor($amount)
                && $existing->kind === $kind
                && $existing->courier_batch_reference === $batch) {
                return $existing;
            }
            $this->invalid('reference', 'That payment reference or courier consignment is already recorded.');
        }
    }

    private function lock(Order $order): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($order->id);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
