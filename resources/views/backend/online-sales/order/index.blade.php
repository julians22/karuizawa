@extends('backend.layouts.app')

@section('title', __('Online Sales Management'))

@section('breadcrumb-links')
@endsection

@section('content')

<x-backend.card>

    <x-slot name="header">
        @lang('Online Sales Management')
    </x-slot>

    <x-slot name="body">
        <div class="alert d-none" role="status" aria-live="polite" data-shipment-copy-message></div>
        @livewire('backend.online-sales.order-table')
    </x-slot>

</x-backend.card>

@endsection
