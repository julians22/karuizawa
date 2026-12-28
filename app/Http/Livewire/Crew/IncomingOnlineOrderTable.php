<?php

namespace App\Http\Livewire\Crew;

use App\Domains\Auth\Models\User;
use App\Models\Order;
use App\Models\OrderShipment;
use App\Services\Crew\IncomingOnlineOrders;
use App\Services\Shipping\BiteshipService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\DateFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;

class IncomingOnlineOrderTable extends DataTableComponent
{
    protected $model = Order::class;

    protected $listeners = ['refresh-crew-orders' => '$refresh'];

    public function boot(): void
    {
        parent::boot();
        $user = auth()->id() ? User::without(['roles', 'permissions', 'store', 'personalData'])->find(auth()->id()) : null;
        abort_unless($user && $user->active && $user->isType(User::TYPE_CREW), 403);
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setDefaultSort('created_at', 'desc');
        $this->setSearchPlaceholder('Search by order number or customer');
    }

    public function builder(): Builder
    {
        return Order::query()->select('orders.*')->without('payments')
            ->crewIncoming(auth()->user())
            ->with([
                'shipment',
                'pic' => fn ($query) => $query->without(['roles', 'permissions', 'store', 'personalData'])->select('id', 'name'),
                'orderItems.product',
            ])
            ->withExists(['payments as confirmed_payment' => fn ($query) => $query->where('payment', 'like', 'midtrans-%')]);
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('Order Status')->options([
                '' => 'All', 'pending' => 'Pending', 'processing' => 'Processing',
                'completed' => 'Completed', 'cancelled' => 'Cancelled',
            ])->filter(fn ($query, $value) => $query->where('orders.status', $value)),
            DateFilter::make('Order Date')
                ->filter(fn ($query, $value) => $query->whereDate('orders.order_date', $value)),
        ];
    }

    public function columns(): array
    {
        return [
            Column::make('Order ID', 'order_number')->searchable()->sortable(),
            Column::make('Customer', 'customer.full_name')->searchable()->sortable(),
            Column::make('Items')->label(fn ($row) => $row->orderItems
                ->map(fn ($item) => $item->quantity . 'x ' . ($item->product?->product_name ?? $item->product?->name ?? 'Item'))
                ->implode(', ')),
            Column::make('Courier', 'shipment.courier_company')
                ->format(fn ($value) => $value ? strtoupper($value) : '-'),
            Column::make('Shipment Status', 'shipment.status')
                ->label(fn ($row) => view('crew.incoming-online.includes.status', ['status' => $row->shipment?->status])),
            Column::make('Order Status', 'status')->sortable()
                ->label(fn ($row) => view('crew.incoming-online.includes.status', ['status' => $row->status])),
            Column::make('PIC')->label(fn ($row) => $row->pic?->name ?? 'Unassigned'),
            Column::make('Biteship IDs')->label(fn ($row) => view('crew.incoming-online.includes.identifiers', ['shipment' => $row->shipment])),
            Column::make('Allocation')->label(fn ($row) => view('crew.incoming-online.includes.allocation', [
                'shipment' => $row->shipment, 'eligible' => $this->isEligible($row),
            ])),
            Column::make('Order Date', 'order_date')->sortable(),
            Column::make('Actions')->label(fn ($row) => view('crew.incoming-online.includes.actions', [
                'order' => $row, 'eligible' => $this->isEligible($row),
                'reprocess' => IncomingOnlineOrders::canReprocess($row),
            ])),
        ];
    }

    private function isEligible(Order $order): bool
    {
        return $order->status === config('enums.order_status.pending')
            && $order->payment === 'midtrans' && $order->confirmed_payment
            && $order->crew_fulfillment
            && ($order->pic_id === null || $order->pic_id === auth()->id())
            && $order->shipment && $order->shipment->status !== OrderShipment::STATUS_COURIER_NOT_FOUND
            && ! in_array($order->shipment->status, [OrderShipment::STATUS_CANCELLED, 'canceled'], true)
            && ! $order->shipment->biteship_order_id
            && in_array($order->shipment->crew_allocation_status, [null, OrderShipment::ALLOCATION_FAILED], true);
    }

    public function process(int $id, IncomingOnlineOrders $incoming, BiteshipService $biteship): void
    {
        $this->runProcess($id, $incoming, $biteship, false);
    }

    public function reprocess(int $id, IncomingOnlineOrders $incoming, BiteshipService $biteship): void
    {
        $this->runProcess($id, $incoming, $biteship, true);
    }

    private function runProcess(int $id, IncomingOnlineOrders $incoming, BiteshipService $biteship, bool $reprocess): void
    {
        try {
            $shipment = $incoming->process(auth()->user(), $id, $biteship, $reprocess);
            if ($shipment->crew_allocation_status === OrderShipment::ALLOCATION_CREATED && ! $shipment->crew_allocation_error) {
                $this->dispatch('crew-orders-changed', message: 'Shipment created. Copy its IDs to find it in Biteship.');
            } else {
                $this->dispatch('crew-orders-error', message: $shipment->crew_allocation_error
                    ?? 'Shipment outcome requires administrator reconciliation.');
            }
        } catch (ValidationException $e) {
            $this->dispatch('crew-orders-error', message: $e->validator->errors()->first());
        }
    }
}
