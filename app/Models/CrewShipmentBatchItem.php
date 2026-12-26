<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrewShipmentBatchItem extends Model
{
    protected $fillable = ['batch_id', 'order_id', 'status', 'error'];

    public function batch()
    {
        return $this->belongsTo(CrewShipmentBatch::class, 'batch_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
