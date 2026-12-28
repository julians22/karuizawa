@if ($eligible || $reprocess)
    <button type="button" class="btn btn-sm btn-outline-primary" wire:click="{{ $reprocess ? 'reprocess' : 'process' }}({{ $order->id }})" wire:loading.attr="disabled" data-crew-process>
        <span wire:loading.remove wire:target="{{ $reprocess ? 'reprocess' : 'process' }}({{ $order->id }})">{{ $reprocess ? 'Reprocess' : 'Process' }}</span>
        <span wire:loading wire:target="{{ $reprocess ? 'reprocess' : 'process' }}({{ $order->id }})">Processing...</span>
    </button>
@endif
