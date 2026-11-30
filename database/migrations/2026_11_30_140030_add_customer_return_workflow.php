<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_cases', function (Blueprint $table): void {
            $table->string('resolution', 24)->nullable();
            $table->boolean('no_physical_return')->default(false);
            $table->string('resolution_reference', 120)->nullable();
            $table->unsignedBigInteger('refund_authorized_minor')->default(0);
        });

        Schema::create('return_case_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_case_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('requested_quantity');
            $table->unsignedInteger('received_quantity')->default(0);
            $table->unsignedInteger('restocked_quantity')->default(0);
            $table->unique(['return_case_id', 'order_item_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('return_case_lines');
        Schema::table('return_cases', function (Blueprint $table): void {
            $table->dropColumn(['resolution', 'no_physical_return', 'resolution_reference', 'refund_authorized_minor']);
        });
    }
};
