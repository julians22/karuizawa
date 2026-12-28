<!doctype html>
<html lang="{{ htmlLang() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ appName() }} | Incoming Online Orders</title>
    <link href="{{ mix('css/backend.css') }}" rel="stylesheet">
    @livewireStyles
</head>
<body class="bg-light">
    <header class="mb-4 header">
        <div class="d-flex align-items-center justify-content-between px-4 container-fluid">
            <a class="header-brand" href="{{ route('crew.index') }}">Incoming Online Orders</a>
            <nav class="d-flex gap-3">
                <a href="{{ route('frontend.user.booking') }}">Customer Booking</a>
                <a href="{{ route('crew.dashboard') }}">Profile</a>
                <form method="POST" action="{{ route('frontend.auth.logout') }}">
                    @csrf
                    <button class="p-0 btn btn-link" type="submit">Logout</button>
                </form>
            </nav>
        </div>
    </header>
    <main class="px-4 container-fluid">
        <div id="crew-incoming" data-count-url="{{ route('crew.incoming-online.count') }}">
            <p>Pending online orders: <span class="bg-primary badge" data-crew-count>Loading</span></p>
            <div class="alert d-none" role="status" aria-live="polite" data-crew-message></div>
        </div>
        <div class="bg-info mb-4 card">
            <div class="card-header"><strong>Incoming Online Orders</strong></div>
            <div class="card-body">
                <div class="alert alert-info">
                    <p>Pending orders are paid and awaiting shipment. Pickup may begin immediately after allocation.</p>
                    <p>Process orders one at a time. Copy the Biteship order ID or waybill ID to find the order and print its label in the Biteship dashboard.</p>
                    <p>Reprocess paid orders with courier not found, including orders assigned to another user.</p>
                    <p>The waybill may arrive later. The table refreshes automatically.</p>
                </div>
                @livewire('crew.incoming-online-order-table')
            </div>
        </div>
    </main>
    @livewireScripts
    <script src="{{ mix('js/manifest.js') }}"></script>
    <script src="{{ mix('js/vendor.js') }}"></script>
    <script src="{{ mix('js/backend.js') }}"></script>
</body>
</html>
