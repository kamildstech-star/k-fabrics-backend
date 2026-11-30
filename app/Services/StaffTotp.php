<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

class StaffTotp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function newSecret(): string
    {
        $bits = implode('', array_map(static fn (string $byte): string => str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT), str_split(random_bytes(20))));

        return implode('', array_map(static fn (string $group): string => self::BASE32[bindec($group)], str_split($bits, 5)));
    }

    public function matchingStep(string $secret, string $code, int $timestamp): ?int
    {
        if (! preg_match('/^[A-Z2-7]{32}$/D', $secret) || ! preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }

        $bits = implode('', array_map(static fn (string $char): string => str_pad(decbin(strpos(self::BASE32, $char)), 5, '0', STR_PAD_LEFT), str_split($secret)));
        $bytes = implode('', array_map(static fn (string $group): string => chr(bindec($group)), str_split($bits, 8)));
        $current = intdiv($timestamp, 30);

        // RFC 6238 (HMAC-SHA1, 6 digits), at most one step of clock drift.
        foreach ([$current, $current - 1, $current + 1] as $counter) {
            if ($counter < 0) {
                continue;
            }
            $mac = hash_hmac('sha1', pack('N2', intdiv($counter, 0x100000000), $counter % 0x100000000), $bytes, true);
            $offset = ord($mac[19]) & 0x0f;
            $value = (unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff) % 1_000_000;
            if (hash_equals(str_pad((string) $value, 6, '0', STR_PAD_LEFT), $code)) {
                return $counter;
            }
        }

        return null;
    }

    public function consume(User $staff, string $code): bool
    {
        if (! $staff->isStaff() || ! $staff->staff_mfa_version) {
            return false;
        }
        try {
            $secret = $staff->staff_mfa_secret;
        } catch (DecryptException) {
            Log::warning('staff.mfa.secret_unreadable', ['staff_id' => $staff->getKey()]);

            return false;
        }
        if (! $secret || ($step = $this->matchingStep($secret, $code, now()->timestamp)) === null) {
            return false;
        }

        // Compare and update atomically so a code cannot be accepted concurrently or replayed.
        return User::query()->whereKey($staff->getKey())
            ->where('role', 'admin')
            ->where('staff_mfa_version', $staff->staff_mfa_version)
            ->where(fn ($query) => $query->whereNull('staff_mfa_last_step')->orWhere('staff_mfa_last_step', '<', $step))
            ->update(['staff_mfa_last_step' => $step]) === 1;
    }
}
