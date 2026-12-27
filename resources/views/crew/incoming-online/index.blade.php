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
    <header class="header mb-4">
        <div class="container-fluid px-4 d-flex justify-content-between align-items-center">
            <a class="header-brand" href="{{ route('crew.index') }}">Incoming Online Orders</a>
            <nav class="d-flex gap-3">
                <a href="{{ route('frontend.user.booking') }}">Customer Booking</a>
                <a href="{{ route('crew.dashboard') }}">Profile</a>
                <form method="POST" action="{{ route('frontend.auth.logout') }}">
                    @csrf
                    <button class="btn btn-link p-0" type="submit">Logout</button>
                </form>
            </nav>
        </div>
    </header>
    <main class="container-fluid px-4">
        <div id="crew-batches" data-base-url="{{ route('crew.incoming-online.index') }}" data-csrf="{{ csrf_token() }}"></div>
        <div class="card mb-4">
            <div class="card-header"><strong>Incoming Online Orders</strong></div>
            <div class="card-body">
                <p>Pending orders are paid and awaiting shipment. Pickup may begin immediately after allocation.</p>
                <p>Select up to 10 orders marked Ready using the table checkboxes, then choose Allocate selected orders.</p>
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
