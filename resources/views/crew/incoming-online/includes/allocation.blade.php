<div>
    @if ($shipment?->crew_allocation_status === \App\Models\OrderShipment::ALLOCATION_SENDING)
        Processing. Contact an administrator if this remains stuck.
    @elseif ($shipment?->crew_allocation_status === \App\Models\OrderShipment::ALLOCATION_UNKNOWN)
        <span class="text-danger">{{ $shipment->crew_allocation_error }}</span>
    @elseif ($shipment?->crew_allocation_status === \App\Models\OrderShipment::ALLOCATION_FAILED)
        <span class="text-danger">{{ $shipment->crew_allocation_error }}</span>
    @elseif ($shipment?->crew_allocation_status === \App\Models\OrderShipment::ALLOCATION_CREATED || $shipment?->biteship_order_id)
        Created
        @if ($shipment->crew_allocation_error)
            <span class="text-danger">{{ $shipment->crew_allocation_error }}</span>
        @endif
    @else
        {{ $eligible ? 'Ready' : 'Not eligible' }}
    @endif
</div>
