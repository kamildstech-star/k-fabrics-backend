<?php

namespace App\Services;

use App\Models\CheckoutAttempt;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CheckoutAttempts
{
    public const CACHE_CONTROL = 'private, no-store';

    private const PLACEMENT_HOURS = 2;

    // Status remains accessible to the bound session for 24h from issuance
    // even after submitting with this attempt is no longer allowed.
    public const RECOVERY_GRACE_HOURS = 22;

    public function register(Request $request): string
    {
        $owner = $this->owner($request);
        $key = 'kfa_'.bin2hex(random_bytes(24));
        CheckoutAttempt::create([
            'key_hash' => $this->hash('key', $key),
            'owner_hash' => $owner,
            'expires_at' => now()->addHours(self::PLACEMENT_HOURS),
        ]);

        return $key;
    }

    public function orderRequest(Request $request, string $key, bool $lock = false): ?CheckoutAttempt
    {
        // Namespace opted-in keys so omitting the header (including after purge)
        // never turns a discarded or expired checkout into a legacy order.
        if (! str_starts_with(strtolower($key), 'kfa_') && ! $request->headers->has('X-Checkout-Attempt')) {
            return null;
        }
        $attempt = $this->bound($request, $key, $lock);
        if ($attempt->expires_at->lte(now())) {
            $this->unavailable(409, 'This checkout attempt expired. Check its status before starting a new checkout.');
        }
        if ($attempt->state === 'discarded') {
            $this->unavailable(409, 'This checkout attempt was discarded. Start a new checkout.');
        }

        return $attempt;
    }

    public function status(Request $request): ?Order
    {
        $attempt = $this->bound($request, (string) $request->header('Idempotency-Key'));

        return $this->placedOrder($request, $attempt);
    }

    public function discard(Request $request): ?Order
    {
        return DB::transaction(function () use ($request): ?Order {
            // The same row is locked before any order/stock/OTP writes in checkout.
            $attempt = $this->bound($request, (string) $request->header('Idempotency-Key'), lock: true);
            if ($attempt->state === 'placed') {
                return $this->placedOrder($request, $attempt, lock: true);
            }
            if ($attempt->state === 'pending') {
                $attempt->update(['state' => 'discarded']);
            }

            return null;
        }, 3);
    }

    public function complete(CheckoutAttempt $attempt, Order $order): void
    {
        // The caller holds the row lock inside the order transaction.
        $attempt->update(['state' => 'placed', 'order_id' => $order->id]);
    }

    public function placedOrder(Request $request, CheckoutAttempt $attempt, bool $lock = false): ?Order
    {
        if ($attempt->state !== 'placed') {
            return null;
        }
        $user = $request->user('web');
        $order = Order::query()->whereKey($attempt->order_id)
            ->when($user,
                fn ($query) => $query->where('user_id', $user->getKey()),
                fn ($query) => $query->whereNull('user_id'),
            )->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $order) {
            $this->unavailable(404, 'Checkout attempt is not available.');
        }

        return $order;
    }

    private function bound(Request $request, string $key, bool $lock = false): CheckoutAttempt
    {
        $owner = $this->owner($request);
        if (! preg_match('/^kfa_[a-f0-9]{48}$/D', $key)) {
            $this->unavailable(404, 'Checkout attempt is not available.');
        }
        $attempt = CheckoutAttempt::query()->where('key_hash', $this->hash('key', $key))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $attempt || ! hash_equals($attempt->owner_hash, $owner)) {
            $this->unavailable(404, 'Checkout attempt is not available.');
        }
        if ($attempt->expires_at->copy()->addHours(self::RECOVERY_GRACE_HOURS)->lte(now())) {
            $this->unavailable(409, 'This checkout recovery expired. Use your saved receipt or order tracking to look for an existing order.');
        }

        return $attempt;
    }

    private function owner(Request $request): string
    {
        $source = $request->headers->get('Origin') ?? $request->headers->get('Referer');
        $origin = $source && preg_match('~^https?://[^/?#]+~i', $source, $matches) ? $matches[0] : null;
        if ($request->attributes->get('sanctum') !== true || ! $request->hasSession()
            || ! in_array($origin, config('cors.allowed_origins'), true)) {
            $this->unavailable(404, 'Checkout attempt is not available.');
        }

        return $this->hash('owner', $request->session()->getId().':'.($request->user('web')?->getKey() ?? 'guest'));
    }

    private function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', "checkout-attempt-".$purpose."\0".$value, (string) config('app.key'));
    }

    private function unavailable(int $status, string $message): never
    {
        abort($status, $message, ['Cache-Control' => self::CACHE_CONTROL]);
    }
}
