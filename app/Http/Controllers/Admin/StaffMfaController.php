<?php

namespace App\Http\Controllers\Admin;

use App\Http\Middleware\EnsureStaffMfa;
use App\Models\User;
use App\Services\StaffTotp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class StaffMfaController
{
    public function show(): Response
    {
        $staff = Auth::guard('web')->user();
        if (! $staff) {
            return redirect()->route('filament.admin.auth.login');
        }
        abort_unless($staff->isStaff(), 403);
        if (! config('staff-auth.require_mfa')) {
            return redirect()->route('filament.admin.pages.dashboard');
        }

        return $this->form($staff);
    }

    public function verify(Request $request, StaffTotp $totp): Response
    {
        $staff = Auth::guard('web')->user();
        if (! $staff) {
            return redirect()->route('filament.admin.auth.login');
        }
        abort_unless($staff->isStaff(), 403);
        if (! config('staff-auth.require_mfa')) {
            return redirect()->route('filament.admin.pages.dashboard');
        }
        if (! $staff->staff_mfa_version) {
            return $this->form($staff, status: 403);
        }

        $account = 'staff-mfa:user:'.$staff->getKey();
        $connection = 'staff-mfa:connection:'.$request->ip();
        if (RateLimiter::tooManyAttempts($account, 5) || RateLimiter::tooManyAttempts($connection, 30)) {
            return $this->form($staff, 'Too many attempts. Wait a few minutes before trying again.', 429)
                ->header('Retry-After', (string) max(RateLimiter::availableIn($account), RateLimiter::availableIn($connection)));
        }
        RateLimiter::hit($account, 300);
        RateLimiter::hit($connection, 300);

        $code = $request->input('code');
        if (! is_string($code) || ! $totp->consume($staff, trim($code))) {
            return $this->form($staff, 'That code could not be verified. Try the next code in your authenticator app.', 422);
        }

        RateLimiter::clear($account);
        $request->session()->regenerate();
        $request->session()->put(EnsureStaffMfa::SESSION_KEY, [
            'user' => $staff->getKey(),
            'version' => $staff->staff_mfa_version,
            'verified_until' => now()->timestamp + (int) config('staff-auth.session_seconds'),
        ]);
        Log::info('staff.mfa.verified', ['staff_id' => $staff->getKey()]);

        return redirect()->route('filament.admin.pages.dashboard');
    }

    private function form(User $staff, ?string $message = null, int $status = 200): Response
    {
        return response()->view('admin.staff-mfa', [
            'enrolled' => filled($staff->staff_mfa_version),
            'message' => $message,
        ], $status)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
