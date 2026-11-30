<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('rto_state', 20)->nullable()->index();
            $table->char('cod_settlement_key', 64)->nullable()->unique();
        });

        Schema::table('order_payments', function (Blueprint $table): void {
            $table->string('courier_name', 100)->nullable();
            $table->string('courier_consignment', 100)->nullable();
            $table->string('courier_batch_reference', 120)->nullable();
            $table->index(['courier_name', 'courier_batch_reference'], 'order_payments_courier_batch_index');
        });

        Schema::create('order_shipment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 32);
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_shipment_events');
        Schema::table('order_payments', function (Blueprint $table): void {
            $table->dropIndex('order_payments_courier_batch_index');
            $table->dropColumn(['courier_name', 'courier_consignment', 'courier_batch_reference']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['rto_state']);
            $table->dropUnique(['cod_settlement_key']);
            $table->dropColumn(['rto_state', 'cod_settlement_key']);
        });
    }
};
