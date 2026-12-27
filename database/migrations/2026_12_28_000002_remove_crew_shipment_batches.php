<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('crew_shipment_batches')->whereNotIn('status', ['finished', 'label_failed', 'label_pending'])->exists()
            || DB::table('crew_shipment_batch_items')->whereNotIn('status', ['failed', 'created'])->exists()
            || DB::table('crew_shipment_batch_items as item')
                ->leftJoin('order_shipments as shipment', 'shipment.order_id', '=', 'item.order_id')
                ->whereNull('shipment.id')->exists()
            || DB::table('crew_shipment_batch_items as item')
                ->leftJoin('order_shipments as shipment', 'shipment.order_id', '=', 'item.order_id')
                ->where('item.status', 'created')
                ->where(fn ($query) => $query->whereNull('shipment.biteship_order_id')->orWhere('shipment.biteship_order_id', ''))
                ->exists()) {
            throw new RuntimeException('Resolve all active or uncertain crew shipment batches before removing them.');
        }

        $failedOrderIds = DB::table('crew_shipment_batch_items')->where('status', 'failed')->distinct()->pluck('order_id');
        foreach ($failedOrderIds as $orderId) {
            $last = DB::table('crew_shipment_batch_items')->where('order_id', $orderId)->orderByDesc('id')->first();
            if ($last && $last->status === 'failed') {
                DB::table('order_shipments')->where('order_id', $orderId)
                    ->where(fn ($query) => $query->whereNull('biteship_order_id')->orWhere('biteship_order_id', ''))
                    ->whereNull('crew_allocation_status')
                    ->update(['crew_allocation_status' => 'failed', 'crew_allocation_error' => $last->error]);
            }
        }

        Schema::drop('crew_shipment_batch_items');
        Schema::drop('crew_shipment_batches');
    }

    public function down(): void
    {
        throw new RuntimeException('Batch history cannot be restored by rollback. Restore a database backup.');
    }
};
