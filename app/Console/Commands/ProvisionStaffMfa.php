<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StaffTotp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProvisionStaffMfa extends Command
{
    protected $signature = 'kf:staff-mfa {email : Existing staff email} {--rotate : Replace an enrolled authenticator and revoke its sessions}';

    protected $description = 'Enroll or recover a staff authenticator from a trusted interactive terminal';

    public function handle(StaffTotp $totp): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('A private interactive terminal is required.');

            return self::FAILURE;
        }
        $staff = User::query()->where('email', trim((string) $this->argument('email')))->first();
        if (! $staff?->isStaff()) {
            $this->error('No staff account matched.');

            return self::FAILURE;
        }
        $version = $staff->staff_mfa_version;
        if ($version !== null && (! $this->option('rotate') || ! $this->confirm('Replace this authenticator and require every current session to verify with the replacement?'))) {
            $this->error('This account already has an authenticator. Rotation requires --rotate and confirmation.');

            return self::FAILURE;
        }
        if (! $this->confirm('This terminal is private and not recorded. Display a new authenticator key?')) {
            return self::FAILURE;
        }

        $secret = $totp->newSecret();
        $this->info('In the staff member’s authenticator app, add a manual time-based key (6 digits, 30 seconds, SHA-1).');
        $this->line($secret);
        $code = trim((string) $this->secret('Enter the current code from the new entry'));
        $step = $totp->matchingStep($secret, $code, now()->timestamp);
        if ($step === null) {
            $this->error('The code did not match. No staff auth settings were changed.');

            return self::FAILURE;
        }

        $staff->forceFill([
            'staff_mfa_secret' => $secret,
            'staff_mfa_version' => Str::random(32),
            'staff_mfa_last_step' => $step,
        ]);
        $updated = User::query()->whereKey($staff->getKey())->where('role', 'admin')
            ->where('staff_mfa_version', $version)
            ->update(array_intersect_key($staff->getAttributes(), array_flip([
                'staff_mfa_secret', 'staff_mfa_version', 'staff_mfa_last_step',
            ])));
        if ($updated !== 1) {
            $this->error('The staff credentials changed while enrolling. No changes applied.');

            return self::FAILURE;
        }

        Log::notice($version === null ? 'staff.mfa.enrolled' : 'staff.mfa.rotated', ['staff_id' => $staff->getKey()]);
        $this->info('Authenticator saved. Clear this terminal’s scrollback and use the next code at sign-in.');

        return self::SUCCESS;
    }
}
