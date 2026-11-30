<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('staff_scope', 24)->nullable();
            $table->text('staff_mfa_secret')->nullable();
            $table->string('staff_mfa_version', 32)->nullable();
            $table->unsignedBigInteger('staff_mfa_last_step')->nullable();
        });
    }

    public function down(): void
    {
        // Do not silently promote scoped accounts to full admin when removing the scope column.
        if (\Illuminate\Support\Facades\DB::table('users')->whereNotNull('staff_scope')->exists()) {
            throw new RuntimeException('Remove or explicitly demote scoped staff accounts before rolling back staff access controls.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['staff_scope', 'staff_mfa_secret', 'staff_mfa_version', 'staff_mfa_last_step']);
        });
    }
};
