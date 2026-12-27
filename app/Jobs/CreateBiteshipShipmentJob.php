<?php

namespace App\Jobs;

use App\Domains\Auth\Models\User;
use App\Models\Order;
use App\Models\OrderShipment;
use App\Services\Shipping\BiteshipService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class CreateBiteshipShipmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(protected int $orderShipmentId, protected ?string $allocationToken = null)
    {
    }

    public $tries = 1;

    public function handle(BiteshipService $biteship): void
    {
        $shipment = OrderShipment::with('order.orderItems.product')->find($this->orderShipmentId);

        if (!$shipment || $shipment->biteship_order_id) {
            return;
        }

        $order = $shipment->order;

        $crewFulfillment = $order->crew_fulfillment;
        if ($crewFulfillment) {
            if (! $this->allocationToken || $shipment->crew_allocation_status !== OrderShipment::ALLOCATION_SENDING
                || $shipment->crew_allocation_token !== $this->allocationToken) {
                return;
            }
            $actor = User::without(['roles', 'permissions', 'store', 'personalData'])->find($order->pic_id);
            if (! $actor || ! $actor->active || ! $actor->isType(User::TYPE_CREW)
                || $order->pic_id !== $actor->id || ! $order->isOnline()
                || $order->status !== config('enums.order_status.pending') || $order->payment !== 'midtrans'
                || ! $order->payments()->where('payment', 'like', 'midtrans-%')->exists()) {
                $this->updateAllocation(OrderShipment::ALLOCATION_FAILED, 'Order is no longer eligible for shipment.');

                return;
            }
        }

        $items = $order->orderItems->map(function ($item) {
            return [
                'name' => $item->product->product_name ?? $item->product->name ?? 'Item',
                'description' => $item->product->product_name ?? $item->product->name ?? 'Item',
                'value' => (float) $item->price,
                'quantity' => (int) $item->quantity,
                'weight' => (int) config('biteship.default_item_weight_gram'),
            ];
        })->values()->all();

        $payload = [
            'origin_contact_name' => config('biteship.origin.contact_name'),
            'origin_contact_phone' => config('biteship.origin.contact_phone'),
            'origin_address' => config('biteship.origin.address'),
            'origin_note' => config('biteship.origin.note'),
            'origin_area_id' => config('biteship.origin.area_id'),
            'origin_postal_code' => config('biteship.origin.postal_code'),

            'destination_contact_name' => $shipment->recipient_name,
            'destination_contact_phone' => $shipment->recipient_phone,
            'destination_contact_email' => $shipment->recipient_email ?? $order->customer?->email,
            'destination_address' => $shipment->recipient_address,
            'destination_area_id' => $shipment->area_id,
            'destination_postal_code' => $shipment->postal_code,
            'destination_latitude' => $shipment->latitude,
            'destination_longitude' => $shipment->longitude,
            'destination_note' => $shipment->note,

            'courier_company' => $shipment->courier_company,
            'courier_type' => $shipment->courier_type,
            'delivery_type' => 'now',
            'order_note' => 'Order ' . $order->order_number,
            'reference_id' => $order->order_number,

            'items' => $items,
        ];

        if ($crewFulfillment) {
            $reserved = DB::transaction(function () use ($shipment, $payload) {
                $current = OrderShipment::whereKey($shipment->id)
                    ->where('crew_allocation_status', OrderShipment::ALLOCATION_SENDING)
                    ->where('crew_allocation_token', $this->allocationToken)
                    ->lockForUpdate()->first();
                if (! $current) {
                    return false;
                }
                $current->update(['raw_request' => $payload]);

                return true;
            });
            if (! $reserved) {
                return;
            }
        }

        try {
            $result = $biteship->createOrder($payload);
        } catch (HttpClientException $th) {
            // Network/API errors must not crash the job - persist the failure so it's visible in the shipment record.
            Log::error('Biteship createOrder threw an exception for order ' . $order->order_number . ': ' . $th->getMessage());
            if ($crewFulfillment) {
                $this->updateAllocation(OrderShipment::ALLOCATION_UNKNOWN, 'Shipment outcome is unknown. Contact an administrator to reconcile with Biteship.');

                return;
            }
            $result = ['success' => false, 'request' => $payload, 'response' => ['error' => $th->getMessage()]];
        }

        $response = $result['response'] ?? [];

        if ($crewFulfillment && (! ($result['success'] ?? false) || empty($response['id']))) {
            $status = $result['status'] ?? null;
            $rejected = in_array($status, [400, 422], true);
            $this->updateAllocation(
                $rejected ? OrderShipment::ALLOCATION_FAILED : OrderShipment::ALLOCATION_UNKNOWN,
                $rejected
                    ? "Biteship rejected the shipment (HTTP {$status})."
                    : 'Shipment outcome is unknown. Contact an administrator to reconcile with Biteship.'
            );
            Log::error('Biteship shipment creation failed for order ' . $order->order_number, ['status' => $status]);

            return;
        }

        $updateData = [
            'raw_request' => $result['request'] ?? $payload,
            'raw_response' => $response,
        ];

        if ($result['success'] ?? false) {
            $updateData['biteship_order_id'] = $response['id'] ?? null;
            $updateData['biteship_tracking_id'] = $response['courier']['tracking_id'] ?? null;
            $updateData['waybill_id'] = $response['courier']['waybill_id'] ?? null;
            $updateData['status'] = $response['status'] ?? OrderShipment::STATUS_CONFIRMED;
        } else {
            $updateData['status'] = OrderShipment::STATUS_COURIER_NOT_FOUND;
            Log::error('Failed to create Biteship shipment for order ' . $order->order_number, $response);
        }

        DB::transaction(function () use ($shipment, $updateData, $result, $response, $crewFulfillment, $order): void {
            if ($crewFulfillment) {
                Order::without('payments')->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $shipment = OrderShipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
                if ($shipment->crew_allocation_status !== OrderShipment::ALLOCATION_SENDING
                    || $shipment->crew_allocation_token !== $this->allocationToken) {
                    $error = 'A late Biteship response requires administrator reconciliation.';
                    $changes = ['crew_allocation_error' => $error];
                    if (! $shipment->biteship_order_id) {
                        $changes['crew_allocation_status'] = OrderShipment::ALLOCATION_UNKNOWN;
                        $changes['crew_allocation_token'] = null;
                    }
                    $shipment->update($changes);
                    Log::critical('Stale crew shipment response requires reconciliation.', [
                        'order_id' => $order->id,
                        'biteship_order_id' => $response['id'] ?? null,
                    ]);
                    return;
                }
                $updateData['crew_allocation_status'] = OrderShipment::ALLOCATION_CREATED;
                $updateData['crew_allocation_error'] = null;
                $updateData['crew_allocation_token'] = null;
            }
            $shipment->update($updateData);

            $shipment->histories()->create([
                'status' => $updateData['status'],
                'note' => $result['success'] ?? false ? 'Shipment created on Biteship' : 'Failed to create shipment on Biteship',
                'raw_payload' => $response,
            ]);

            if ($crewFulfillment) {
                Order::whereKey($order->id)
                    ->where('status', config('enums.order_status.pending'))
                    ->update(['status' => config('enums.order_status.processing')]);
            }
        });
    }

    private function updateAllocation(string $status, string $error): void
    {
        OrderShipment::whereKey($this->orderShipmentId)
            ->where('crew_allocation_status', OrderShipment::ALLOCATION_SENDING)
            ->where('crew_allocation_token', $this->allocationToken)
            ->update(['crew_allocation_status' => $status, 'crew_allocation_error' => $error, 'crew_allocation_token' => null]);
    }
}
