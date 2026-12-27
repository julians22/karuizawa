@if ($eligible)
    <button type="button" class="btn btn-sm btn-outline-primary" wire:click="process({{ $order->id }})" wire:loading.attr="disabled" data-crew-process>
        <span wire:loading.remove wire:target="process({{ $order->id }})">Process</span>
        <span wire:loading wire:target="process({{ $order->id }})">Processing...</span>
    </button>
@endif
