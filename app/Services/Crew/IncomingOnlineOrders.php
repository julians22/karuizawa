<?php

namespace App\Services\Crew;

use App\Domains\Auth\Models\User;
use App\Jobs\CreateBiteshipShipmentJob;
use App\Models\Order;
use App\Models\OrderShipment;
use App\Services\Shipping\BiteshipService;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class IncomingOnlineOrders
{
    public function process(User $actor, int $orderId, BiteshipService $biteship, bool $reprocess = false, bool $confirmed = false): OrderShipment
    {
        $admin = $actor->isType(User::TYPE_ADMIN);
        $verified = null;
        if ($reprocess && $admin) {
            abort_unless($actor->active, 403);
            $order = Order::without('payments')->with('shipment')->findOrFail($orderId);
            if ($order->shipment?->biteship_order_id) {
                if (! $confirmed) {
                    throw ValidationException::withMessages(['order' => 'Confirm the previous shipment was checked with Biteship.']);
                }
                try {
                    $verified = $biteship->getOrder($order->shipment->biteship_order_id);
                } catch (HttpClientException|RuntimeException $exception) {
                    Log::error('Biteship reprocessing verification failed.', ['order_id' => $order->id, 'error_type' => $exception::class]);
                    throw ValidationException::withMessages(['order' => 'Could not verify the Biteship order.']);
                }
                if (($verified['id'] ?? null) !== $order->shipment->biteship_order_id
                    || ($verified['reference_id'] ?? null) !== $order->order_number
                    || ($verified['status'] ?? null) !== OrderShipment::STATUS_COURIER_NOT_FOUND) {
                    throw ValidationException::withMessages(['order' => 'Biteship did not confirm courier not found for this order.']);
                }
            }
        }

        $token = (string) Str::uuid();
        $shipmentId = DB::transaction(function () use ($actor, $orderId, $token, $reprocess, $verified) {
            $user = $this->lockActor($actor);
            $order = Order::without('payments')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $this->assertEligible($order, $user);
            $shipment = $order->shipment()->lockForUpdate()->first();
            $retryExisting = $user->isType(User::TYPE_ADMIN) && $reprocess && $shipment
                && $shipment->status === OrderShipment::STATUS_COURIER_NOT_FOUND
                && $shipment->biteship_order_id && ($verified['id'] ?? null) === $shipment->biteship_order_id
                && ($verified['reference_id'] ?? null) === $order->order_number;
            if (! $shipment || in_array($shipment->status, [OrderShipment::STATUS_CANCELLED, 'canceled'], true)
                || ($reprocess && (! $user->isType(User::TYPE_ADMIN) || $shipment->status !== OrderShipment::STATUS_COURIER_NOT_FOUND))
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
                    'note' => 'Previous shipment verified by administrator before reprocessing',
                    'raw_payload' => [
                        'biteship_order_id' => $shipment->biteship_order_id,
                        'waybill_id' => $shipment->waybill_id,
                        'biteship_tracking_id' => $shipment->biteship_tracking_id,
                        'verified_order' => $verified,
                        'admin_id' => $user->id,
                    ],
                ]);
                $shipment->fill([
                    'biteship_order_id' => null,
                    'biteship_tracking_id' => null,
                    'waybill_id' => null,
                    'status' => OrderShipment::STATUS_PENDING,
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

        (new CreateBiteshipShipmentJob($shipmentId, $token))->handle($biteship);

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

    private function assertEligible(Order $order, User $user): void
    {
        $crew = $user->isType(User::TYPE_CREW);
        if (! $order->isOnline()
            || ($crew && (! $order->crew_fulfillment || ($order->pic_id !== null && $order->pic_id !== $user->id)))
            || ! in_array($order->status, $crew
                ? [config('enums.order_status.pending')]
                : [config('enums.order_status.pending'), config('enums.order_status.processing')], true)
            || $order->payment !== 'midtrans'
            || ! $order->payments()->where('payment', 'like', 'midtrans-%')->exists()) {
            throw ValidationException::withMessages(['order' => 'This order is not available for processing.']);
        }
    }
}
