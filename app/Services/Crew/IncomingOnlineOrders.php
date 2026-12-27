<?php

namespace App\Services\Crew;

use App\Domains\Auth\Models\User;
use App\Jobs\CreateBiteshipShipmentJob;
use App\Models\Order;
use App\Models\OrderShipment;
use App\Services\Shipping\BiteshipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IncomingOnlineOrders
{
    public function process(User $actor, int $orderId, BiteshipService $biteship): OrderShipment
    {
        $token = (string) Str::uuid();
        $shipmentId = DB::transaction(function () use ($actor, $orderId, $token) {
            $user = $this->lockCrew($actor);
            $order = Order::without('payments')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $this->assertEligible($order, $user);
            $shipment = $order->shipment()->lockForUpdate()->first();
            if (! $shipment || $shipment->biteship_order_id
                || ! in_array($shipment->crew_allocation_status, [null, OrderShipment::ALLOCATION_FAILED], true)) {
                throw ValidationException::withMessages(['order' => 'This shipment is already allocated or requires reconciliation.']);
            }

            $order->pic_id = $user->id;
            $order->save();
            $shipment->update([
                'crew_allocation_status' => OrderShipment::ALLOCATION_SENDING,
                'crew_allocation_token' => $token,
                'crew_allocation_error' => null,
            ]);

            return $shipment->id;
        });

        (new CreateBiteshipShipmentJob($shipmentId, $token))->handle($biteship);

        return OrderShipment::findOrFail($shipmentId);
    }

    private function lockCrew(User $actor): User
    {
        $user = User::without(['roles', 'permissions', 'store', 'personalData'])
            ->whereKey($actor->id)->lockForUpdate()->first();
        abort_unless($user && $user->active && $user->isType(User::TYPE_CREW), 403);

        return $user;
    }

    private function assertEligible(Order $order, User $user): void
    {
        if (! $order->crew_fulfillment || ! $order->isOnline()
            || $order->status !== config('enums.order_status.pending')
            || $order->payment !== 'midtrans'
            || ! $order->payments()->where('payment', 'like', 'midtrans-%')->exists()
            || ($order->pic_id !== null && $order->pic_id !== $user->id)) {
            throw ValidationException::withMessages(['order' => 'This order is not available for this crew member.']);
        }
    }
}
