<?php

namespace App\Http\Controllers\Backend\OnlineSales;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderShipment;
use App\Services\Crew\IncomingOnlineOrders;
use App\Services\Shipping\BiteshipService;
use Illuminate\Http\Request;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class OrderController extends Controller
{
    public function index()
    {
        return view('backend.online-sales.order.index');
    }

    public function show(Order $order)
    {
        $order->load('orderItems.product', 'customer', 'store', 'shipment.histories', 'shipment.customerAddress');
        $needsReconciliation = $order->isOnline() && $order->shipment
            && in_array($order->shipment->crew_allocation_status, [OrderShipment::ALLOCATION_UNKNOWN, OrderShipment::ALLOCATION_SENDING], true);

        return view('backend.online-sales.order.show', compact('order', 'needsReconciliation'));
    }

    public function reconcileShipment(Request $request, Order $order, BiteshipService $biteship)
    {
        $data = $request->validate([
            'resolution' => ['required', 'in:not_created,created'],
            'confirmation' => ['accepted'],
            'biteship_order_id' => ['required_if:resolution,created', 'nullable', 'string', 'max:255'],
        ]);
        if (! $order->isOnline()) {
            return back()->withFlashDanger(__('This order is not an online order.'));
        }

        $external = null;
        if ($data['resolution'] === 'created') {
            try {
                $external = $biteship->getOrder($data['biteship_order_id']);
            } catch (HttpClientException|RuntimeException $e) {
                Log::error('Biteship shipment reconciliation lookup failed.', ['order_id' => $order->id, 'error_type' => $e::class]);

                return back()->withFlashDanger(__('Could not verify the Biteship order.'));
            }
            if (($external['id'] ?? null) !== $data['biteship_order_id']
                || ($external['reference_id'] ?? null) !== $order->order_number) {
                return back()->withFlashDanger(__('Biteship order ID or reference does not match.'));
            }
        }

        DB::transaction(function () use ($order, $data, $external, $request) {
            $locked = Order::without('payments')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $shipment = $locked->shipment()->lockForUpdate()->first();
            if (! $shipment || $shipment->biteship_order_id
                || ! in_array($shipment->crew_allocation_status, [OrderShipment::ALLOCATION_UNKNOWN, OrderShipment::ALLOCATION_SENDING], true)) {
                throw ValidationException::withMessages(['resolution' => 'The shipment is no longer awaiting reconciliation.']);
            }
            if ($data['resolution'] === 'not_created') {
                $shipment->update([
                    'crew_allocation_status' => OrderShipment::ALLOCATION_FAILED,
                    'crew_allocation_error' => 'Administrator verified that no shipment was created.',
                    'crew_allocation_token' => null,
                ]);
            } else {
                $shipment->update([
                    'biteship_order_id' => $external['id'],
                    'biteship_tracking_id' => $external['courier']['tracking_id'] ?? null,
                    'waybill_id' => $external['courier']['waybill_id'] ?? null,
                    'status' => $external['status'] ?? OrderShipment::STATUS_CONFIRMED,
                    'raw_response' => $external,
                    'crew_allocation_status' => OrderShipment::ALLOCATION_CREATED,
                    'crew_allocation_error' => null,
                    'crew_allocation_token' => null,
                ]);
                $shipment->histories()->create([
                    'status' => $shipment->status,
                    'note' => 'Shipment reconciled by administrator',
                    'raw_payload' => $external,
                ]);
                Order::whereKey($locked->id)->where('status', config('enums.order_status.pending'))
                    ->update(['status' => config('enums.order_status.processing')]);
            }
            Log::notice('Crew shipment reconciled by administrator.', [
                'order_id' => $locked->id,
                'admin_id' => $request->user()->id,
                'resolution' => $data['resolution'],
            ]);
        });

        return back()->withFlashSuccess(__('Shipment reconciliation saved.'));
    }

    public function retryShipment(Request $request, Order $order, IncomingOnlineOrders $incoming, BiteshipService $biteship)
    {
        try {
            $shipment = $incoming->process(
                $request->user(),
                $order->id,
                $biteship,
                $request->boolean('reprocess'),
                $request->boolean('confirmation')
            );
        } catch (ValidationException $e) {
            return back()->withFlashDanger($e->validator->errors()->first());
        }

        if ($shipment->crew_allocation_status !== OrderShipment::ALLOCATION_CREATED || $shipment->crew_allocation_error) {
            return back()->withFlashDanger($shipment->crew_allocation_error
                ?? __('Shipment outcome requires administrator reconciliation.'));
        }

        return back()->withFlashSuccess(__('Shipment created. Copy its IDs to find it in Biteship.'));
    }

    public function trackShipment(Order $order, BiteshipService $biteship)
    {
        $order->load('shipment');

        if (!$order->shipment || !$order->shipment->biteship_tracking_id) {
            return redirect()->route('admin.online-sales.order.index')
                ->withFlashDanger(__('No tracking ID available yet for this order.'));
        }

        try {
            $tracking = $biteship->trackOrder($order->shipment->biteship_tracking_id);
            if (($tracking['success'] ?? false) !== true || ! is_array($tracking['history'] ?? null)) {
                throw new RuntimeException('Biteship tracking information is unavailable.');
            }

            foreach ($tracking['history'] as $entry) {
                if (! is_array($entry)) {
                    throw new RuntimeException('Biteship returned invalid tracking history.');
                }
                foreach (['status', 'note', 'service_type', 'updated_at'] as $field) {
                    if (isset($entry[$field]) && ! is_string($entry[$field])) {
                        throw new RuntimeException('Biteship returned invalid tracking history.');
                    }
                }
            }
        } catch (HttpClientException|RuntimeException $e) {
            Log::warning('Biteship tracking lookup failed.', ['order_id' => $order->id, 'error_type' => $e::class]);

            return redirect()->route('admin.online-sales.order.index')
                ->withFlashDanger(__('Tracking information is unavailable. Please try again later.'));
        }

        return view('backend.online-sales.order.tracking', compact('order', 'tracking'));
    }
}
