<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_shipments', function (Blueprint $table) {
            $table->string('crew_allocation_status')->nullable();
            $table->uuid('crew_allocation_token')->nullable();
            $table->text('crew_allocation_error')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('order_shipments')->whereNotNull('crew_allocation_status')->exists()) {
            throw new RuntimeException('Crew allocation data exists. Restore a backup before rolling back.');
        }

        Schema::table('order_shipments', function (Blueprint $table) {
            $table->dropColumn(['crew_allocation_status', 'crew_allocation_token', 'crew_allocation_error']);
        });
    }
};
