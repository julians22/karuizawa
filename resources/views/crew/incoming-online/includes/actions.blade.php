@if ($eligible && $order->pic_id === null)
    <button type="button" class="btn btn-sm btn-outline-primary" wire:click="claim({{ $order->id }})">Claim</button>
@endif
