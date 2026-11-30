<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_attempts', function (Blueprint $table): void {
            $table->id();
            $table->char('key_hash', 64)->unique();
            $table->char('owner_hash', 64);
            $table->foreignId('order_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('state', 12)->default('pending');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_attempts');
    }
};
