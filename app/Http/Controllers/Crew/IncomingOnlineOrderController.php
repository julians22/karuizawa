<?php

namespace App\Http\Controllers\Crew;

use App\Domains\Auth\Models\User;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderShipment;
use App\Services\Crew\IncomingOnlineOrders;
use App\Services\Shipping\BiteshipService;
use Illuminate\Http\Request;

class IncomingOnlineOrderController extends Controller
{
    public function __construct()
    {
        $this->middleware(function (Request $request, $next) {
            $user = $request->user();
            abort_unless($user && $user->active && $user->isType(User::TYPE_CREW), 403);

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $orders = Order::query()->without('payments')->crewIncoming($request->user())
            ->with(['customer:id,full_name', 'pic' => fn ($query) => $query->without(['roles', 'permissions', 'store', 'personalData'])->select('id', 'name'), 'shipment', 'orderItems.product'])
            ->withExists(['payments as confirmed_payment' => fn ($query) => $query->where('payment', 'like', 'midtrans-%')])
            ->latest('id')->paginate(10);

        return response()->json([
            'data' => $orders->getCollection()->map(fn ($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer' => $order->customer?->full_name,
                'status' => $order->status,
                'pic' => $order->pic?->name,
                'pic_id' => $order->pic_id,
                'shipment_status' => $order->shipment?->status,
                'biteship_order_id' => $order->shipment?->biteship_order_id,
                'waybill_id' => $order->shipment?->waybill_id,
                'allocation_status' => $order->shipment?->crew_allocation_status,
                'allocation_error' => $order->shipment?->crew_allocation_error,
                'eligible' => $order->status === config('enums.order_status.pending')
                    && $order->payment === 'midtrans' && $order->confirmed_payment
                    && $order->crew_fulfillment && ($order->pic_id === null || $order->pic_id === $request->user()->id)
                    && $order->shipment && ! $order->shipment->biteship_order_id
                    && ! in_array($order->shipment->status, [OrderShipment::STATUS_COURIER_NOT_FOUND, OrderShipment::STATUS_CANCELLED, 'canceled'], true)
                    && in_array($order->shipment->crew_allocation_status, [null, OrderShipment::ALLOCATION_FAILED], true),
                'reprocess_eligible' => IncomingOnlineOrders::canReprocess($order),
                'items' => $order->orderItems->map(fn ($item) => [
                    'name' => $item->product?->product_name ?? $item->product?->name ?? 'Item',
                    'quantity' => $item->quantity,
                ]),
            ]),
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
        ]);
    }

    public function count(Request $request)
    {
        return response()->json(['count' => Order::without('payments')->visibleToCrew($request->user())->pendingOnline()->count()]);
    }

    public function process(Request $request, Order $order, IncomingOnlineOrders $incoming, BiteshipService $biteship)
    {
        $validated = $request->validate(['reprocess' => ['sometimes', 'boolean']]);
        $shipment = $incoming->process($request->user(), $order->id, $biteship, $validated['reprocess'] ?? false);
        if ($shipment->crew_allocation_status !== OrderShipment::ALLOCATION_CREATED || $shipment->crew_allocation_error) {
            return response()->json([
                'message' => $shipment->crew_allocation_error ?? 'Shipment outcome requires administrator reconciliation.',
                'allocation_status' => $shipment->crew_allocation_status,
            ], $shipment->crew_allocation_status === OrderShipment::ALLOCATION_FAILED ? 422 : 409);
        }

        return response()->json([
            'message' => 'Shipment created.',
            'biteship_order_id' => $shipment->biteship_order_id,
            'waybill_id' => $shipment->waybill_id,
        ]);
    }
}
