@php
    $color = match ($status) {
        'pending', 'picking_up', 'dropping_off' => 'warning',
        'processing', 'confirmed', 'allocated', 'picked' => 'info',
        'completed', 'delivered' => 'success',
        'cancelled', 'canceled', 'courier_not_found', 'returned' => 'danger',
        default => 'secondary',
    };
@endphp
<span class="badge bg-{{ $color }}{{ $color === 'warning' ? ' text-dark' : '' }}">{{ $status ? str($status)->headline() : '-' }}</span>
