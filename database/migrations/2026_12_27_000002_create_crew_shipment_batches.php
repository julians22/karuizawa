<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crew_shipment_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('queued');
            $table->string('label_id')->nullable();
            $table->uuid('label_attempt')->nullable();
            $table->json('label_result')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('crew_shipment_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('crew_shipment_batches')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('status')->default('queued');
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['batch_id', 'order_id']);
            $table->index(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crew_shipment_batch_items');
        Schema::dropIfExists('crew_shipment_batches');
    }
};
