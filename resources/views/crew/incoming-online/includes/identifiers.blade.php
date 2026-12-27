<div>
    @foreach (['Biteship order ID' => $shipment?->biteship_order_id, 'Waybill ID' => $shipment?->waybill_id] as $label => $value)
        <div class="mb-1">
            <strong>{{ $label }}:</strong>
            <span>{{ $value ?: 'Pending' }}</span>
            @if ($value)
                <button type="button" class="btn btn-sm btn-outline-secondary" data-crew-copy="{{ $value }}" aria-label="Copy {{ $label }}">Copy</button>
            @endif
        </div>
    @endforeach
</div>
