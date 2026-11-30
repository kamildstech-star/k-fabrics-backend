<?php

namespace App\Models;

use App\Services\CatalogStock;
use App\Services\Money;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnCase extends Model
{
    public const TYPES = [
        'exchange' => 'Exchange',
        'return' => 'Return',
        'problem' => 'Report a problem',
    ];

    public const REASONS = [
        'fit' => 'Size or fit',
        'incorrect_item' => 'Wrong or missing item',
        'damaged' => 'Damage or defect',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'submitted' => 'Submitted',
        'under_review' => 'Under review',
        'approved' => 'Approved for handling',
        'received' => 'Return received',
        'inspected' => 'Return inspected',
        'declined' => 'Declined',
        'closed' => 'Closed',
    ];

    public const RESOLUTIONS = [
        'refund' => 'Refund to be recorded after external payment',
        'exchange' => 'Replacement exchange (record dispatch before closing)',
        'no_action' => 'No refund or exchange',
    ];

    protected $fillable = ['order_id', 'reference', 'type', 'reason', 'description'];

    protected $hidden = ['staff_note', 'status_history', 'handled_by', 'refund_authorized_minor', 'resolution_reference', 'no_physical_return'];

    protected $attributes = ['status' => 'submitted'];

    protected function casts(): array
    {
        return ['status_history' => 'array', 'refund_authorized_minor' => 'integer', 'no_physical_return' => 'boolean'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReturnCaseLine::class);
    }

    public function nextOptions(): array
    {
        $allowed = match ($this->status) {
            'submitted' => ['under_review'],
            'under_review' => ['approved', 'declined'],
            'approved' => ['received'],
            'received' => ['inspected'],
            'inspected' => ['closed'],
            default => [],
        };

        return array_intersect_key(self::STATUSES, array_flip($allowed));
    }

    /** Caller must already hold the order lock; all case mutations use the same lock order. */
    public static function refundAuthorizationFor(Order $locked): int
    {
        return (int) self::query()->where('order_id', $locked->getKey())
            ->whereIn('status', ['inspected', 'closed'])->where('resolution', 'refund')
            ->lockForUpdate()->first()?->refund_authorized_minor;
    }

    public function advance(string $status, User $staff, ?string $note, array $details = []): void
    {
        abort_unless($staff->exists && $staff->canManagePayments(), 403);
        DB::transaction(function () use ($status, $staff, $note, $details): void {
            $order = Order::query()->lockForUpdate()->findOrFail($this->order_id);
            $case = self::query()->lockForUpdate()->findOrFail($this->getKey());
            if (! array_key_exists($status, $case->nextOptions())) {
                $this->invalid('status', 'That status is no longer available. Refresh and try again.');
            }
            $note = trim((string) $note);
            if (mb_strlen($note) > 1000) {
                $this->invalid('staff_note', 'Enter a note of up to 1,000 characters.');
            }

            $changes = [];
            if (in_array($status, ['received', 'inspected'], true)) {
                $lines = $case->lines()->with('item')->get();
                if ($status === 'received') {
                    $received = 0;
                    foreach ($lines as $line) {
                        $quantity = $this->quantity($details, $line, $line->requested_quantity);
                        $line->update(['received_quantity' => $quantity]);
                        $received += $quantity;
                    }
                    // A missing item or an older unstructured case has nothing
                    // we can safely put into stock. Require an explicit exception.
                    if ($received === 0 && (empty($details['no_physical_return']) || $note === '')) {
                        $this->invalid('staff_note', 'Enter received quantities, or confirm why no physical return is needed.');
                    }
                    $changes['no_physical_return'] = $received === 0;
                } else {
                    if ($note === '') {
                        $this->invalid('staff_note', 'Record the inspection findings or the reason no inspection was possible.');
                    }
                    $resolution = $details['resolution'] ?? null;
                    if (! is_string($resolution) || ! array_key_exists($resolution, self::RESOLUTIONS)) {
                        $this->invalid('resolution', 'Choose a resolution.');
                    }
                    $changes['resolution'] = $resolution;
                    if ($resolution === 'refund') {
                        $amount = (string) ($details['refund_amount'] ?? '');
                        $merchandiseNet = max(0, Money::minor($order->subtotal) - Money::minor($order->discount_amount));
                        // Prorate net merchandise value across discounted items;
                        // shipping and unrelated order lines are not refundable here.
                        $gross = $lines->sum(fn (ReturnCaseLine $line): int =>
                            Money::minor($line->item->unit_price) * ($case->no_physical_return ? $line->requested_quantity : $line->received_quantity));
                        $subtotal = Money::minor($order->subtotal);
                        $proportional = $subtotal > 0
                            ? BigInteger::of($gross)->multipliedBy($merchandiseNet)->quotient($subtotal)->toInt()
                            : 0;
                        $max = min($merchandiseNet, $proportional, Money::minor($order->total_amount));
                        if (! preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount)
                            || Money::minor($amount) <= 0 || Money::minor($amount) > $max) {
                            $this->invalid('refund_amount', 'Enter a positive refund no higher than the affected merchandise value after discounts.');
                        }
                        $changes['refund_authorized_minor'] = Money::minor($amount);
                    }

                    // Use the same lock order as checkout and cancellation. Pre-sort
                    // lines by variant ID before making any inventory adjustments.
                    foreach ($lines->sortBy('item.variant_id') as $line) {
                        $quantity = $this->quantity($details, $line, $line->received_quantity);
                        if ($quantity === 0) {
                            continue;
                        }
                        $item = $line->item;
                        $variant = $item->variant;
                        if (! $variant || $variant->size === 'Custom' || $item->size === 'Custom'
                            || $item->stitchingRequest()->exists() || $quantity > ($item->reserved_quantity ?? 0)) {
                            $this->invalid('quantities', 'Only inspected sellable ready-to-wear items reserved on this order can be restocked.');
                        }
                        app(CatalogStock::class)->adjust($variant, $quantity, 'Inspected customer return '.$case->reference, $staff);
                        $line->update(['restocked_quantity' => $quantity]);
                    }
                }
            }

            if ($status === 'closed') {
                if ($case->resolution === 'exchange') {
                    $reference = trim((string) ($details['resolution_reference'] ?? ''));
                    if ($reference === '' || mb_strlen($reference) > 120) {
                        $this->invalid('resolution_reference', 'Enter the actual replacement dispatch reference.');
                    }
                    $changes['resolution_reference'] = $reference;
                } elseif ($case->resolution === 'refund') {
                    $refunds = (int) $order->payments()->where('kind', 'refund')->sum('amount_minor');
                    if ($refunds < $case->refund_authorized_minor) {
                        $this->invalid('status', 'Record the completed external refund in the order ledger before closing the case.');
                    }
                }
            }

            $history = $case->status_history ?: [];
            $history[] = [
                'from' => $case->status, 'to' => $status, 'staff_id' => $staff->getKey(),
                'at' => now()->toISOString(), 'note' => $note === '' ? null : $note,
                ...$changes,
            ];
            $case->forceFill([
                'status' => $status, 'staff_note' => $note !== '' ? $note : $case->staff_note, 'handled_by' => $staff->getKey(),
                'status_history' => $history,
                ...$changes,
            ])->save();
        }, 3);

        $this->refresh();
    }

    private function quantity(array $details, ReturnCaseLine $line, int $maximum): int
    {
        $quantity = $details['quantities'][$line->getKey()] ?? 0;
        $valid = is_int($quantity) || (is_string($quantity) && preg_match('/^\d{1,10}$/D', $quantity));
        if (! $valid || (int) $quantity < 0 || (int) $quantity > $maximum) {
            $this->invalid('quantities', 'Enter whole quantities within the allowed range for each line.');
        }

        return (int) $quantity;
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
