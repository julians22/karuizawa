<?php

namespace App\Models;

use App\Domains\Auth\Models\User;
use App\Models\Traits\Uniqueid;
use App\Models\Traits\WithoutAppends;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory, Uniqueid, WithoutAppends;

    protected $fillable = [
        'uuid',
        'customer_id',
        'store_id',
        'user_id',
        'total_price',
        'discount',
        'discount_details',
        'payment',
        'bank',
        'status',
        'order_number',
        'order_date',
        'midtrans_order_id',
        'accurate_order_number',
        'accurate_order_id',
        'accurate_sync_date',
        'source',
        'crew_fulfillment',
    ];

    protected $casts = [
        'discount_details' => 'array',
        'order_date' => 'datetime:Y-m-d h:i',
        'accurate_sync_date' => 'datetime:Y-m-d H:i:s',
        'crew_fulfillment' => 'boolean',
    ];

    protected $appends = ['down_payment_amount', 'completion_amount', 'remaining_amount'];

    protected $with = ['payments'];

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function pic()
    {
        return $this->belongsTo(User::class, 'pic_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function downPaymentResponse()
    {
        return $this->hasOne(DownPaymentResponse::class);
    }

    public function shipment()
    {
        return $this->hasOne(OrderShipment::class);
    }

    public function scopeOnline($query)
    {
        return $query->where('source', 'online');
    }

    public function scopeOffline($query)
    {
        return $query->where('source', 'offline');
    }

    public function scopePendingOnline($query)
    {
        return $query->online()->where('status', config('enums.order_status.pending'));
    }

    public function scopeVisibleToCrew($query, User $user)
    {
        return $query->where('orders.crew_fulfillment', true)
            ->where(fn ($query) => $query->whereNull('orders.pic_id')->orWhere('orders.pic_id', $user->id));
    }

    public function scopeCrewIncoming($query, User $user)
    {
        return $query->where('orders.source', 'online')
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->visibleToCrew($user)->where('orders.status', config('enums.order_status.pending')))
                ->orWhere(fn ($query) => $query->whereIn('orders.status', [
                    config('enums.order_status.processing'),
                    config('enums.order_status.completed'),
                    config('enums.order_status.cancelled'),
                ])->where('orders.pic_id', $user->id))
                ->orWhere(fn ($query) => $query
                    ->whereIn('orders.status', [config('enums.order_status.pending'), config('enums.order_status.processing')])
                    ->where('orders.payment', 'midtrans')
                    ->whereHas('payments', fn ($query) => $query->where('payment', 'like', 'midtrans-%'))
                    ->whereHas('shipment', fn ($query) => $query->where('status', OrderShipment::STATUS_COURIER_NOT_FOUND))));
    }

    public function isOnline(): bool
    {
        return $this->source === 'online';
    }

    public function hasSemiCustom()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->where('product_type', 'App\Models\SemiCustomProduct');
        })->exists();
    }

    public function hasSemiCustomOuter()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->where('product_type', 'App\Models\SemiCustomOuterProduct');
        })->exists();
    }

    public function hasSemiCustomLightJacket()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->where('product_type', 'App\Models\SemiCustomLightJacketProduct');
        })->exists();
    }

    public function hasSemiCustomProducts()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->whereIn('product_type', [
                'App\Models\SemiCustomProduct',
                'App\Models\SemiCustomOuterProduct',
                'App\Models\SemiCustomLightJacketProduct'
            ]);
        })->exists();
    }

    public function getDownPaymentAmountAttribute()
    {
        return $this->payments()->where('is_downpayment', 1)->sum('amount');
    }

    public function getCompletionAmountAttribute()
    {
        return $this->payments()->where('is_downpayment', 0)->sum('amount');
    }

    public function getRemainingAmountAttribute()
    {
        return $this->total_price - $this->payments()->sum('amount');
    }

    public function hasDownPayment()
    {
        return $this->payments()->where('is_downpayment', 1)->exists();
    }

    public function hasCompletionPayment()
    {
        return $this->payments()->where('is_downpayment', 0)->exists();
    }

    public function isPaymentComplete()
    {
        $totalPayments = $this->payments()->sum('amount');
        return $totalPayments == $this->total_price;
    }

    public function isSyncedToAccurate()
    {
        return ($this->accurate_order_id != null && $this->accurate_order_number != null) && $this->accurate_sync_date != null;
    }

    public function isPending()
    {
        return $this->status == config('enums.order_status.pending');
    }

    public function isProcessing()
    {
        return $this->status == config('enums.order_status.processing');
    }

    public function isCompleted()
    {
        return $this->status == config('enums.order_status.completed');
    }

    public function isCancelled()
    {
        return $this->status == config('enums.order_status.cancelled');
    }

    public function getSemiCustomProductsAttribute()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->where('product_type', 'App\Models\SemiCustomProduct');
        })->get();
    }

    public function getSemiCustomOuterProductsAttribute()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->where('product_type', 'App\Models\SemiCustomOuterProduct');
        })->get();
    }

    public function getSemiCustomLightJacketProductsAttribute()
    {
        return $this->orderItems()->whereHas('product', function ($query) {
            $query->where('product_type', 'App\Models\SemiCustomLightJacketProduct');
        })->get();
    }
}
