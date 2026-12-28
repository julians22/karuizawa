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
    public static function canReprocess(Order $order): bool
    {
        $shipment = $order->shipment;

        return $order->isOnline() && $order->payment === 'midtrans' && $order->confirmed_payment
            && in_array($order->status, [config('enums.order_status.pending'), config('enums.order_status.processing')], true)
            && $shipment && $shipment->status === OrderShipment::STATUS_COURIER_NOT_FOUND
            && in_array($shipment->crew_allocation_status, [null, OrderShipment::ALLOCATION_FAILED, OrderShipment::ALLOCATION_CREATED], true)
            && ($shipment->biteship_order_id
                ? ! $shipment->crew_allocation_error
                : $shipment->crew_allocation_status !== OrderShipment::ALLOCATION_CREATED);
    }

    public function process(User $actor, int $orderId, BiteshipService $biteship, bool $reprocess = false): OrderShipment
    {
        $token = (string) Str::uuid();
        $shipmentId = DB::transaction(function () use ($actor, $orderId, $token, $reprocess) {
            $user = $this->lockActor($actor);
            $order = Order::without('payments')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $shipment = $order->shipment()->lockForUpdate()->first();
            $this->assertEligible($order, $user, $reprocess);
            $retryExisting = $reprocess && $shipment && $shipment->biteship_order_id;
            if (! $shipment || in_array($shipment->status, [OrderShipment::STATUS_CANCELLED, 'canceled'], true)
                || ($reprocess && $shipment->status !== OrderShipment::STATUS_COURIER_NOT_FOUND)
                || (! $reprocess && $shipment->status === OrderShipment::STATUS_COURIER_NOT_FOUND)
                || ($shipment->biteship_order_id && ! $retryExisting)
                || ! in_array($shipment->crew_allocation_status, $retryExisting
                    ? [null, OrderShipment::ALLOCATION_FAILED, OrderShipment::ALLOCATION_CREATED]
                    : [null, OrderShipment::ALLOCATION_FAILED], true)
                || ($retryExisting && $shipment->crew_allocation_error)) {
                throw ValidationException::withMessages(['order' => 'This shipment is already allocated or requires reconciliation.']);
            }

            if ($retryExisting) {
                $shipment->histories()->create([
                    'status' => $shipment->status,
                    'note' => 'Previous shipment replaced after courier not found',
                    'raw_payload' => [
                        'biteship_order_id' => $shipment->biteship_order_id,
                        'waybill_id' => $shipment->waybill_id,
                        'biteship_tracking_id' => $shipment->biteship_tracking_id,
                        'actor_id' => $user->id,
                    ],
                ]);
                $shipment->fill([
                    'biteship_order_id' => null,
                    'biteship_tracking_id' => null,
                    'waybill_id' => null,
                ]);
            }
            $order->pic_id = $user->id;
            $order->save();
            $shipment->fill([
                'crew_allocation_status' => OrderShipment::ALLOCATION_SENDING,
                'crew_allocation_token' => $token,
                'crew_allocation_error' => null,
            ]);
            $shipment->save();

            return $shipment->id;
        });

        (new CreateBiteshipShipmentJob($shipmentId, $token, $reprocess))->handle($biteship);

        return OrderShipment::findOrFail($shipmentId);
    }

    private function lockActor(User $actor): User
    {
        $user = User::without(['roles', 'permissions', 'store', 'personalData'])
            ->whereKey($actor->id)->lockForUpdate()->first();
        abort_unless($user && $user->active
            && ($user->isType(User::TYPE_CREW) || $user->isType(User::TYPE_ADMIN)), 403);

        return $user;
    }

    private function assertEligible(Order $order, User $user, bool $reprocess): void
    {
        $crew = $user->isType(User::TYPE_CREW);
        if (! $order->isOnline()
            || ($crew && ! $reprocess && (! $order->crew_fulfillment || ($order->pic_id !== null && $order->pic_id !== $user->id)))
            || ! in_array($order->status, $crew && ! $reprocess
                ? [config('enums.order_status.pending')]
                : [config('enums.order_status.pending'), config('enums.order_status.processing')], true)
            || $order->payment !== 'midtrans'
            || ! $order->payments()->where('payment', 'like', 'midtrans-%')->exists()) {
            throw ValidationException::withMessages(['order' => 'This order is not available for processing.']);
        }
    }
}
