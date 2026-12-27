<?php

namespace App\Http\Controllers\Api\OnlineSales;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderShipment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    /**
     * Handle Biteship order status and waybill ID webhooks.
     *
     * @see https://biteship.com/id/docs/api/webhook/overview
     */
    public function biteship(Request $request)
    {
        if (env('REGISTER_STEP_WEBHOOK') == true){
            Log::info('Step Registration Hit');

            return response()->json(['success' => true, 'message' => 'Webhook registration step'], 200);
        }

        if (!$this->hasValidAuthentication($request)) {
            Log::warning('Rejected Biteship webhook with invalid authentication');

            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $payload = $request->all();
        $event = $payload['event'] ?? null;

        if (!in_array($event, ['order.status', 'order.waybill_id'], true)) {
            Log::warning('Rejected Biteship webhook with unsupported event', [
                'event' => $event,
                'payload' => $payload,
            ]);

            return response()->json(['success' => false, 'message' => 'Invalid payload'], 422);
        }

        $biteshipOrderId = $payload['order_id'] ?? null;
        $waybillId = $payload['courier_waybill_id'] ?? null;
        $status = $payload['status'] ?? null;

        if (!$biteshipOrderId || ($event === 'order.status' && !$status) || ($event === 'order.waybill_id' && !$waybillId)) {
            Log::warning('Rejected Biteship webhook with missing required fields', [
                'event' => $event,
                'payload' => $payload,
            ]);

            return response()->json(['success' => false, 'message' => 'Invalid payload'], 422);
        }

        $shipment = OrderShipment::where('biteship_order_id', $biteshipOrderId)->first();

        if (!$shipment) {
            Log::warning('Biteship webhook for unknown order', ['order_id' => $biteshipOrderId]);

            return response()->json(['success' => false, 'message' => 'Shipment not found'], 404);
        }

        $updated = DB::transaction(function () use ($shipment, $biteshipOrderId, $event, $status, $payload, $waybillId) {
            Order::without('payments')->whereKey($shipment->order_id)->lockForUpdate()->firstOrFail();
            $shipment = OrderShipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($shipment->biteship_order_id !== $biteshipOrderId) {
                return false;
            }
            if ($event === 'order.status') {
                $shipment->update([
                    'status' => $status,
                    'biteship_tracking_id' => $payload['courier_tracking_id'] ?? $shipment->biteship_tracking_id,
                    'waybill_id' => $waybillId ?? $shipment->waybill_id,
                    'raw_response' => $payload,
                ]);

                $shipment->histories()->create([
                    'status' => $status,
                    'note' => $payload['courier_note'] ?? null,
                    'raw_payload' => $payload,
                ]);

                if ($status === OrderShipment::STATUS_DELIVERED) {
                    $shipment->order()->update([
                        'status' => config('enums.order_status.completed'),
                    ]);
                }

                if (in_array($status, [OrderShipment::STATUS_CANCELLED, 'canceled'], true)) {
                    $shipment->order()->update([
                        'status' => config('enums.order_status.cancelled'),
                    ]);
                }
            } else {
                $shipment->update([
                    'waybill_id' => $waybillId,
                    'raw_response' => $payload,
                ]);

                $shipment->histories()->create([
                    'status' => $shipment->status,
                    'note' => 'Waybill ID updated by Biteship',
                    'raw_payload' => $payload,
                ]);
            }

            return true;
        });

        if (! $updated) {
            Log::warning('Biteship webhook for superseded order', ['order_id' => $biteshipOrderId]);

            return response()->json(['success' => false, 'message' => 'Shipment not found'], 404);
        }

        return response()->json(['success' => true]);
    }

    private function hasValidAuthentication(Request $request): bool
    {
        $signatureKey = config('biteship.webhook_signature_key');
        $signatureSecret = config('biteship.webhook_signature_secret');

        if ($signatureKey !== null || $signatureSecret !== null) {
            if (!is_string($signatureKey) || $signatureKey === '' || !is_string($signatureSecret) || $signatureSecret === '') {
                Log::error('Biteship webhook signature configuration is incomplete');

                return false;
            }

            $providedSecret = $request->header($signatureKey);

            return is_string($providedSecret) && hash_equals($signatureSecret, $providedSecret);
        }

        $token = config('biteship.webhook_token');
        $providedToken = $request->header('Authorization');

        return is_string($token)
            && $token !== ''
            && is_string($providedToken)
            && hash_equals($token, $providedToken);
    }
}
