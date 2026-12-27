<span>{{ $value ?: '-' }}</span>
@if ($value)
    <button type="button" class="btn btn-sm btn-outline-secondary" data-shipment-copy="{{ $value }}" aria-label="Copy {{ $label }}">Copy</button>
@endif
