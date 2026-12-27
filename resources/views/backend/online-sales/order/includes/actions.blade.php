<x-utils.view-button :href="route('admin.online-sales.order.show', ['order' => $order])" />

@php
    $shipment = $order->shipment;
    $cancelled = in_array($shipment?->status, [\App\Models\OrderShipment::STATUS_CANCELLED, 'canceled'], true);
    $reprocess = $shipment?->status === \App\Models\OrderShipment::STATUS_COURIER_NOT_FOUND;
    $eligible = $shipment && ! $cancelled && $order->payment === 'midtrans' && $order->confirmed_payment
        && in_array($order->status, [config('enums.order_status.pending'), config('enums.order_status.processing')], true)
        && in_array($shipment->crew_allocation_status, [null, \App\Models\OrderShipment::ALLOCATION_FAILED], true)
        && ! $shipment->biteship_order_id;
    $verifyReprocess = $reprocess && $shipment->biteship_order_id && ! $shipment->crew_allocation_error
        && $order->payment === 'midtrans' && $order->confirmed_payment
        && in_array($order->status, [config('enums.order_status.pending'), config('enums.order_status.processing')], true)
        && in_array($shipment->crew_allocation_status, [null, \App\Models\OrderShipment::ALLOCATION_FAILED, \App\Models\OrderShipment::ALLOCATION_CREATED], true);
@endphp

@if ($cancelled)
    <span class="text-danger">Contact the customer immediately and process the refund in Midtrans.</span>
@elseif ($verifyReprocess)
    <a class="btn btn-sm btn-warning" href="{{ route('admin.online-sales.order.show', $order) }}#reprocess-shipment">Reprocess</a>
@elseif ($eligible)
    <form class="d-inline" method="POST" action="{{ route('admin.online-sales.order.retry-shipment', $order) }}">
        @csrf
        @if ($reprocess)<input type="hidden" name="reprocess" value="1">@endif
        <button type="submit" class="btn btn-sm btn-primary" onclick="this.disabled = true; this.form.submit();">
            {{ $reprocess ? 'Reprocess' : 'Process' }}
        </button>
    </form>
@endif

@if ($shipment?->biteship_tracking_id)
    <x-utils.form-button :action="route('admin.online-sales.order.track-shipment', [$order])" method="post" name="confirm-item" button-class="btn btn-sm btn-secondary">
        @lang('Track Shipment')
    </x-utils.form-button>
@endif
