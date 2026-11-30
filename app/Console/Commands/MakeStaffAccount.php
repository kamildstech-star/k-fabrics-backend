<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class MakeStaffAccount extends Command
{
    protected $signature = 'kf:make-admin {--role=admin : Owner-level admin or restricted fulfillment}';

    protected $description = 'Create a new K. Fabrics staff account with an interactive password prompt';

    public function handle(): int
    {
        $role = $this->option('role');
        if (! $this->input->isInteractive() || ! in_array($role, ['admin', 'fulfillment'], true)) {
            $this->error('Use an interactive terminal and choose admin or fulfillment.');

            return self::FAILURE;
        }
        $name = trim((string) $this->ask('Administrator name'));
        $email = Str::lower(trim((string) $this->ask('Administrator email')));
        $password = $this->secret('Administrator password (at least 12 characters)');
        $confirmation = $this->secret('Confirm administrator password');

        $validation = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', 'unique:users,email'], 'password' => ['required', 'confirmed', Password::min(12)]],
        );
        if ($validation->fails()) {
            foreach ($validation->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $staff = new User(['name' => $name, 'email' => $email, 'role' => 'admin', 'password' => $password]);
        if ($role === 'fulfillment') {
            $staff->staff_scope = 'fulfillment';
        }
        $staff->save();
        Log::notice('staff.account.created', ['staff_id' => $staff->getKey(), 'scope' => $role]);
        $this->info('Staff account created. Provision its authenticator with kf:staff-mfa before production sign-in.');

        return self::SUCCESS;
    }
}
