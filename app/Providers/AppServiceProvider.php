<?php

namespace App\Providers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Filament invokes Gate before callbacks even for resources without a policy.
        // New resources default to denied for fulfillment staff.
        Gate::before(function (User $staff, string $ability, array $arguments): ?bool {
            if (! $staff->isFulfillmentStaff()) {
                return null;
            }
            $subject = $arguments[0] ?? null;
            $model = is_object($subject) ? $subject::class : $subject;

            return match ($model) {
                Order::class => in_array($ability, ['viewAny', 'view', 'update'], true),
                OrderItem::class => in_array($ability, ['viewAny', 'view'], true),
                default => false,
            };
        });

        RateLimiter::for('auth-entry', function (Request $request): array {
            $identity = hash('sha256', strtolower(trim((string) $request->string('email'))) . '|' . $request->ip());

            return [
                Limit::perMinute(20)->by('storefront-auth-ip:' . $request->ip()),
                Limit::perMinute(5)->by('storefront-auth-login:' . $identity),
            ];
        });
    }
}
