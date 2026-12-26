<?php

namespace App\Models;

use App\Domains\Auth\Models\User;
use Illuminate\Database\Eloquent\Model;

class CrewShipmentBatch extends Model
{
    protected $fillable = ['user_id', 'status', 'label_id', 'label_result', 'error'];

    protected $casts = ['label_result' => 'array'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(CrewShipmentBatchItem::class, 'batch_id');
    }
}
