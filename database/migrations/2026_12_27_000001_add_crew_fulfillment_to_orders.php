<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';
        if ($sqlite) {
            // Laravel 10 cannot add SQLite foreign keys through Schema::table.
            $grammar = DB::connection()->getQueryGrammar();
            DB::statement('ALTER TABLE ' . $grammar->wrapTable('orders') . ' ADD COLUMN '
                . $grammar->wrap('pic_id') . ' INTEGER REFERENCES ' . $grammar->wrapTable('users')
                . ' (' . $grammar->wrap('id') . ') ON DELETE SET NULL');
        }

        Schema::table('orders', function (Blueprint $table) use ($sqlite) {
            if (! $sqlite) {
                $table->foreignId('pic_id')->nullable()->constrained('users')->nullOnDelete();
            }
            $table->index('pic_id', 'orders_crew_pic_index');
            $table->boolean('crew_fulfillment')->default(false);
            $table->index(['status', 'source', 'crew_fulfillment'], 'orders_crew_queue_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_crew_queue_index');
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $table->dropForeign(['pic_id']);
            }
            $table->dropIndex('orders_crew_pic_index');
            $table->dropColumn('pic_id');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('crew_fulfillment');
        });
    }
};
