@extends('backend.layouts.app')

@section('title', __('Shipment Tracking'))

@section('breadcrumb-links')
@endsection

@section('content')
<x-backend.card>
    <x-slot name="header">
        @lang('Shipment Tracking') - {{ $order->order_number }}
    </x-slot>

    <x-slot name="body">
        <a href="{{ route('admin.online-sales.order.index') }}" class="btn btn-secondary mb-3">@lang('Back to Orders')</a>

        @if (count($tracking['history']))
            <div class="table-responsive">
                <table class="table table-bordered table-sm table-striped">
                    <thead>
                        <tr>
                            <th>@lang('Status')</th>
                            <th>@lang('Note')</th>
                            <th>@lang('Service Type')</th>
                            <th>@lang('Updated At')</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($tracking['history'] as $entry)
                            <tr>
                                <td>{{ $entry['status'] ?? '-' }}</td>
                                <td>{{ $entry['note'] ?? '-' }}</td>
                                <td>{{ $entry['service_type'] ?? '-' }}</td>
                                <td>{{ $entry['updated_at'] ?? '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p>@lang('No tracking history available yet.')</p>
        @endif
    </x-slot>
</x-backend.card>
@endsection
