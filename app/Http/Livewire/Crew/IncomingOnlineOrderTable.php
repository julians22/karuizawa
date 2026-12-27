<?php

namespace App\Http\Livewire\Crew;

use App\Domains\Auth\Models\User;
use App\Models\Order;
use App\Services\Crew\IncomingOnlineOrders;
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
        $this->setBulkActions(['allocate' => 'Allocate selected orders']);
        $this->setHideBulkActionsWhenEmptyEnabled();
        $this->setClearSelectedOnSearch(true);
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
            ->withExists(['crewShipmentItems as allocation_blocked' => fn ($query) => $query->whereIn('status', ['queued', 'sending', 'unknown', 'created'])])
            ->withExists(['payments as confirmed_payment' => fn ($query) => $query->where('payment', 'like', 'midtrans-%')]);
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('Order Status')->options([
                '' => 'All', 'pending' => 'Pending', 'processing' => 'Processing',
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
                ->format(fn ($value) => $value ? str($value)->headline() : '-'),
            Column::make('Order Status', 'status')->sortable(),
            Column::make('PIC')->label(fn ($row) => $row->pic?->name ?? 'Unassigned'),
            Column::make('Allocation')->label(fn ($row) => $this->isEligible($row) ? 'Ready' : 'Not eligible'),
            Column::make('Order Date', 'order_date')->sortable(),
            Column::make('Actions')->label(fn ($row) => view('crew.incoming-online.includes.actions', [
                'order' => $row, 'eligible' => $this->isEligible($row),
            ])),
        ];
    }

    private function isEligible(Order $order): bool
    {
        return $order->status === config('enums.order_status.pending')
            && $order->payment === 'midtrans' && $order->confirmed_payment
            && $order->shipment && ! $order->shipment->biteship_order_id && ! $order->allocation_blocked;
    }

    public function claim(int $id, IncomingOnlineOrders $incoming): void
    {
        try {
            $incoming->claim(auth()->user(), $id);
            $this->dispatch('crew-orders-changed');
        } catch (ValidationException $e) {
            $this->dispatch('crew-orders-error', message: $e->validator->errors()->first());
        }
    }

    public function allocate(IncomingOnlineOrders $incoming): void
    {
        try {
            $batch = $incoming->createBatch(auth()->user(), $this->getSelected());
            $this->clearSelected();
            $this->dispatch('crew-batch-created', id: $batch->id);
        } catch (ValidationException $e) {
            $this->dispatch('crew-orders-error', message: $e->validator->errors()->first());
        }
    }
}
