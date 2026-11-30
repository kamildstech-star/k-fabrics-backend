<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ReturnCase;
use App\Services\OrderTracking;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderReturnController extends Controller
{
    public function store(Request $request, OrderTracking $tracking): JsonResponse
    {
        $input = $request->validate($this->proof() + [
            'type' => ['required', Rule::in(array_keys(ReturnCase::TYPES))],
            'reason' => ['required', Rule::in(array_keys(ReturnCase::REASONS))],
            'description' => ['required', 'string', 'max:1000'],
            'lines' => ['sometimes', 'array', 'max:50'],
            'lines.*' => ['array:order_item_id,quantity'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);

        $order = $this->verifiedOrder($request, $tracking, $input);
        if (! $order) {
            return $this->notFound();
        }

        try {
            [$case, $created] = DB::transaction(function () use ($order, $input): array {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->getKey());
                $case = ReturnCase::query()->where('order_id', $locked->getKey())->first();
                if ($case) {
                    return [$case, false];
                }
                if ($locked->order_status !== 'delivered') {
                    return [null, false];
                }

                $items = $locked->items()->get()->keyBy('id');
                $lines = $input['lines'] ?? [];
                // Older storefronts omit "lines"; keep their request notes intact.
                // A storefront using this field must select actual order items.
                if (array_key_exists('lines', $input) && $items->isNotEmpty() && $lines === []) {
                    throw ValidationException::withMessages(['lines' => 'Choose at least one item and enter its quantity.']);
                }
                foreach ($lines as $line) {
                    if (! isset($items[$line['order_item_id']])
                        || (int) $line['quantity'] > $items[$line['order_item_id']]->quantity) {
                        throw ValidationException::withMessages(['lines' => 'Choose items from this order and enter quantities within the order limits.']);
                    }
                }

                $case = ReturnCase::create([
                    'order_id' => $locked->getKey(),
                    'reference' => 'KR-'.Str::ulid(),
                    'type' => $input['type'],
                    'reason' => $input['reason'],
                    'description' => $input['description'],
                ]);
                foreach ($lines as $line) {
                    $case->lines()->create([
                        'order_item_id' => $line['order_item_id'],
                        'requested_quantity' => $line['quantity'],
                    ]);
                }

                return [$case, true];
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // Repeated or simultaneous submissions resolve to the same case.
            $case = ReturnCase::query()->where('order_id', $order->getKey())->first();
            if (! $case) {
                throw $exception;
            }
            $created = false;
        }

        if (! $case) {
            return $this->reply(['message' => 'The order must be marked delivered before you can submit a return or exchange request online.'], 409);
        }

        return $this->reply(['data' => $this->summary($case)], $created ? 201 : 200);
    }

    public function options(Request $request, OrderTracking $tracking): JsonResponse
    {
        $order = $this->verifiedOrder($request, $tracking, $request->validate($this->proof()));
        if (! $order) {
            return $this->notFound();
        }
        $case = ReturnCase::query()->where('order_id', $order->getKey())->first();
        if ($case) {
            return $this->reply(['data' => ['case' => $this->summary($case), 'lines' => []]]);
        }
        if ($order->order_status !== 'delivered') {
            return $this->reply(['message' => 'The order must be marked delivered before you can submit a return or exchange request online.'], 409);
        }

        return $this->reply(['data' => ['case' => null, 'lines' => $order->items()->orderBy('id')->get()
            ->map(fn (OrderItem $item): array => [
                'id' => $item->getKey(),
                'name' => $item->product_name,
                'size' => $item->size,
                'color' => $item->color,
                'quantity' => $item->quantity,
            ])->all()]]);
    }

    public function status(Request $request, OrderTracking $tracking): JsonResponse
    {
        $order = $this->verifiedOrder($request, $tracking, $request->validate($this->proof()));
        if (! $order) {
            return $this->notFound();
        }
        $case = ReturnCase::query()->where('order_id', $order->getKey())->first();

        return $this->reply(['data' => $case ? $this->summary($case) : null]);
    }

    private function proof(): array
    {
        return [
            'order_number' => ['required', 'string', 'max:50'],
            'tracking_token' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function verifiedOrder(Request $request, OrderTracking $tracking, array $input): ?Order
    {
        $number = strtoupper(trim($input['order_number']));
        if ($user = $request->user('web')) {
            $owned = Order::query()->where('user_id', $user->getAuthIdentifier())->where('order_number', $number)->first();
            if ($owned) {
                return $owned;
            }
        }
        if ($token = $input['tracking_token'] ?? null) {
            return $tracking->lookup($number, $token);
        }

        return null;
    }

    private function summary(ReturnCase $case): array
    {
        return [
            'reference' => $case->reference,
            'type' => $case->type,
            'status' => $case->status,
            'submitted_at' => $case->created_at?->toISOString(),
            'updated_at' => $case->updated_at?->toISOString(),
            ...($case->status === 'closed' && $case->resolution ? ['resolution' => $case->resolution] : []),
        ];
    }

    private function notFound(): JsonResponse
    {
        return $this->reply(['message' => 'Order not found. Check the order number and use its private tracking code or the account that placed it.'], 404);
    }

    private function reply(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }
}
