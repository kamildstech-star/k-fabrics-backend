<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStaffMfa
{
    public const SESSION_KEY = 'kf_staff_mfa_verified';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('filament.admin.auth.logout')) {
            return $next($request);
        }
        $staff = Auth::guard('web')->user();
        abort_unless($staff?->isStaff(), 403);
        if (config('staff-auth.require_mfa')) {
            $marker = $request->session()->get(self::SESSION_KEY);
            if (! is_array($marker) || ! $staff->staff_mfa_version
                || ($marker['user'] ?? null) !== $staff->getKey()
                || ($marker['version'] ?? null) !== $staff->staff_mfa_version
                || ($marker['verified_until'] ?? 0) <= now()->timestamp) {
                if ($request->expectsJson() || $request->headers->has('X-Livewire')) {
                    abort(403, 'Staff verification required. Reload the admin page to continue.');
                }

                return redirect()->route('staff.mfa.show');
            }
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
