<?php

namespace App\Http\Controllers\Crew;

use App\Domains\Auth\Models\User;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessCrewShipmentBatch;
use App\Models\CrewShipmentBatch;
use App\Models\Order;
use App\Services\Shipping\BiteshipService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

class IncomingOnlineOrderController extends Controller
{
    public function __construct()
    {
        $this->middleware(function (Request $request, $next) {
            $user = $request->user();
            abort_unless($user && $user->active && $user->isType(User::TYPE_CREW), 403);

            return $next($request);
        });
    }

    private function visibleOrders(User $user): Builder
    {
        return Order::query()->without('payments')->where('crew_fulfillment', true)
            ->where(function ($query) use ($user) {
                $query->whereNull('pic_id')->orWhere('pic_id', $user->id);
            });
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $orders = $this->visibleOrders($user)->online()
            ->where(function ($query) use ($user) {
                $query->where('status', config('enums.order_status.pending'))
                    ->orWhere(function ($query) use ($user) {
                        $query->where('status', config('enums.order_status.processing'))->where('pic_id', $user->id);
                    });
            })
            ->with(['customer:id,full_name', 'pic' => fn ($query) => $query->without(['roles', 'permissions', 'store', 'personalData'])->select('id', 'name'), 'shipment', 'orderItems.product'])
            ->withExists(['crewShipmentItems as allocation_blocked' => fn ($query) => $query->whereIn('status', ['queued', 'sending', 'unknown', 'created'])])
            ->withExists(['payments as confirmed_payment' => fn ($query) => $query->where('payment', 'like', 'midtrans-%')])
            ->latest('id')->paginate(10);

        return response()->json([
            'data' => $orders->getCollection()->map(fn ($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer' => $order->customer?->full_name,
                'status' => $order->status,
                'pic' => $order->pic?->name,
                'pic_id' => $order->pic_id,
                'shipment_status' => $order->shipment?->status,
                'eligible' => $order->status === config('enums.order_status.pending')
                    && $order->payment === 'midtrans' && $order->confirmed_payment
                    && $order->shipment && ! $order->shipment->biteship_order_id && ! $order->allocation_blocked,
                'items' => $order->orderItems->map(fn ($item) => [
                    'name' => $item->product?->product_name ?? $item->product?->name ?? 'Item',
                    'quantity' => $item->quantity,
                ]),
            ]),
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
        ]);
    }

    public function count(Request $request)
    {
        return response()->json(['count' => $this->visibleOrders($request->user())->pendingOnline()->count()]);
    }

    public function claim(Request $request, Order $order)
    {
        DB::transaction(function () use ($request, $order) {
            $user = $this->lockCrew($request);
            $locked = Order::without('payments')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($locked, $user);
            $locked->pic_id = $user->id;
            $locked->save();
        });

        return response()->json(['message' => 'Order claimed.']);
    }

    public function createBatch(Request $request)
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:10'],
            'order_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $ids = $data['order_ids'];
        sort($ids);

        $batch = DB::transaction(function () use ($ids, $request) {
            $user = $this->lockCrew($request);
            $orders = Order::without('payments')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($orders->count() !== count($ids)) {
                throw ValidationException::withMessages(['order_ids' => 'One or more orders no longer exist.']);
            }

            foreach ($orders as $order) {
                $this->assertEligible($order, $user);
                if (! $order->shipment || $order->shipment->biteship_order_id ||
                    $order->crewShipmentItems()->whereIn('status', ['queued', 'sending', 'unknown', 'created'])->exists()) {
                    throw ValidationException::withMessages(['order_ids' => 'An order is already allocated or has an unresolved shipment.']);
                }
            }

            $batch = CrewShipmentBatch::create(['user_id' => $user->id, 'status' => 'queued']);
            foreach ($orders as $order) {
                $order->pic_id = $user->id;
                $order->save();
                $batch->items()->create(['order_id' => $order->id, 'status' => 'queued']);
            }

            return $batch;
        });

        ProcessCrewShipmentBatch::dispatch($batch->id);

        return response()->json(['id' => $batch->id], 202);
    }

    private function lockCrew(Request $request): User
    {
        $user = User::without(['roles', 'permissions', 'store', 'personalData'])
            ->whereKey($request->user()->id)->lockForUpdate()->first();
        abort_unless($user && $user->active && $user->isType(User::TYPE_CREW), 403);

        return $user;
    }

    private function assertEligible(Order $order, User $user): void
    {
        if (! $order->crew_fulfillment || ! $order->isOnline()
            || $order->status !== config('enums.order_status.pending')
            || $order->payment !== 'midtrans'
            || ! $order->payments()->where('payment', 'like', 'midtrans-%')->exists()
            || ($order->pic_id !== null && $order->pic_id !== $user->id)) {
            throw ValidationException::withMessages(['order_ids' => 'An order is not available for this crew member.']);
        }
    }

    public function batches(Request $request)
    {
        $batches = CrewShipmentBatch::where('user_id', $request->user()->id)->latest('id')->paginate(10);

        return response()->json(['data' => $batches->map(fn ($batch) => [
            'id' => $batch->id,
            'status' => $batch->status,
            'created_at' => $batch->created_at,
        ]), 'current_page' => $batches->currentPage(), 'last_page' => $batches->lastPage()]);
    }

    public function showBatch(Request $request, CrewShipmentBatch $batch, BiteshipService $biteship)
    {
        $this->authorizeBatch($request->user(), $batch);
        if ($batch->status === 'label_pending' && $batch->label_id) {
            try {
                $response = $biteship->getBulkShippingLabels($batch->label_id);
                $label = $response['bulk_label'] ?? null;
                if (! ($response['success'] ?? false) || ! is_array($label) || ($label['id'] ?? null) !== $batch->label_id
                    || ! in_array($label['status'] ?? null, ['pending', 'processing', 'completed', 'failed'], true)) {
                    throw new RuntimeException('Invalid Biteship label response.');
                }
                CrewShipmentBatch::whereKey($batch->id)->where('status', 'label_pending')
                    ->where('label_id', $batch->label_id)->update([
                    'label_result' => json_encode($label, JSON_THROW_ON_ERROR),
                    'status' => in_array($label['status'] ?? null, ['completed', 'failed'], true) ? 'finished' : 'label_pending',
                ]);
                $batch->refresh();
            } catch (HttpClientException|RuntimeException|JsonException $e) {
                Log::error('Bulk label status request failed.', ['batch_id' => $batch->id, 'error_type' => $e::class]);

                return response()->json(['message' => 'Could not retrieve label status. Try again.'], 502);
            }
        }

        $batch->load(['items.order' => fn ($query) => $query->without('payments')->with('shipment')]);
        $label = $batch->label_result ?? [];

        return response()->json([
            'id' => $batch->id,
            'status' => $batch->status,
            'error' => $batch->error,
            'can_retry_labels' => $batch->items->contains('status', 'created')
                && ($batch->status === 'label_failed'
                    || ($batch->status === 'finished' && (! $batch->label_id || ($label['status'] ?? null) === 'failed'
                        || $this->hasUnlabelledCreatedOrders($batch)))),
            'can_recover' => in_array($batch->status, ['queued', 'processing', 'label_queued', 'label_creating'], true)
                && $batch->updated_at->lte(now()->subMinutes(15)),
            'items' => $batch->items->map(fn ($item) => [
                'order_number' => $item->order->order_number,
                'status' => $item->status,
                'error' => $item->error,
            ]),
            'label' => $batch->label_id ? [
                'status' => $label['status'] ?? null,
                'error' => $label['error_message'] ?? null,
                'processed_count' => $label['processed_count'] ?? null,
                'order_count' => $label['order_count'] ?? null,
                'print_url' => $this->safeLabelUrl($label['file_url'] ?? null)
                    ? route('crew.incoming-online.print', $batch) : null,
            ] : null,
        ]);
    }

    public function retryLabels(Request $request, CrewShipmentBatch $batch)
    {
        $this->authorizeBatch($request->user(), $batch);
        $labelFailed = ($batch->label_result['status'] ?? null) === 'failed';
        if (! ($batch->status === 'label_failed' || ($batch->status === 'finished' && (! $batch->label_id || $labelFailed
                || $this->hasUnlabelledCreatedOrders($batch))))
            || ! $batch->items()->where('status', 'created')->exists()) {
            return response()->json(['message' => 'Labels cannot be retried for this batch.'], 422);
        }
        $updated = CrewShipmentBatch::whereKey($batch->id)->where('status', $batch->status)
            ->update(['status' => 'label_queued', 'error' => null]);
        if (! $updated) {
            return response()->json(['message' => 'Label generation is already in progress.'], 409);
        }

        ProcessCrewShipmentBatch::dispatch($batch->id, true);

        return response()->json(['message' => 'Label generation queued.'], 202);
    }

    public function recoverBatch(Request $request, CrewShipmentBatch $batch)
    {
        $this->authorizeBatch($request->user(), $batch);
        if ($batch->updated_at->gt(now()->subMinutes(15))) {
            return response()->json(['message' => 'This batch is not yet eligible for recovery.'], 422);
        }

        if (in_array($batch->status, ['queued', 'label_queued'], true)) {
            ProcessCrewShipmentBatch::dispatch($batch->id, $batch->status === 'label_queued');

            return response()->json(['message' => 'Batch processing queued.'], 202);
        }

        if ($batch->status === 'label_creating') {
            $updated = CrewShipmentBatch::whereKey($batch->id)->where('status', 'label_creating')
                ->where('updated_at', '<=', now()->subMinutes(15))
                ->update(['status' => 'label_failed', 'error' => 'Label request interrupted. Retry labels.']);
            return response()->json(['message' => $updated ? 'Label request can be retried.' : 'Batch status changed.'], $updated ? 200 : 409);
        }

        $updated = DB::transaction(function () use ($batch) {
            $updated = CrewShipmentBatch::whereKey($batch->id)->where('status', 'processing')
                ->where('updated_at', '<=', now()->subMinutes(15))
                ->update(['status' => 'interrupted', 'error' => 'Batch interrupted. Reconcile unknown shipments before retrying.']);
            if (! $updated) {
                return false;
            }
            $batch->items()->where('status', 'sending')->update([
                'status' => 'unknown', 'error' => 'Shipment outcome is unknown. Contact an administrator to reconcile with Biteship.',
            ]);
            $batch->items()->where('status', 'queued')->update([
                'status' => 'failed', 'error' => 'Shipment was not sent. Select the order again to retry.',
            ]);
            $batch->update(['status' => 'finished']);

            return true;
        });
        if (! $updated) {
            return response()->json(['message' => 'Batch is not eligible for recovery.'], 409);
        }

        return response()->json(['message' => 'Batch recovered. Review each order before retrying.']);
    }

    public function print(Request $request, CrewShipmentBatch $batch)
    {
        $this->authorizeBatch($request->user(), $batch);
        $label = $batch->label_result ?? [];
        $url = $label['file_url'] ?? null;
        abort_unless(($label['status'] ?? null) === 'completed' && $this->safeLabelUrl($url), 404);

        return redirect()->away($url);
    }

    private function authorizeBatch(User $user, CrewShipmentBatch $batch): void
    {
        abort_unless($batch->user_id === $user->id, 403);
        abort_if($batch->items()->whereHas('order', fn ($query) => $query->whereNull('pic_id')->orWhere('pic_id', '!=', $user->id))->exists(), 403);
    }

    private function hasUnlabelledCreatedOrders(CrewShipmentBatch $batch): bool
    {
        $label = $batch->label_result ?? [];
        if (($label['status'] ?? null) !== 'completed' || ! is_array($label['order_ids'] ?? null)) {
            return false;
        }
        $batch->loadMissing(['items.order' => fn ($query) => $query->without('payments')->with('shipment')]);
        $createdIds = $batch->items->where('status', 'created')
            ->map(fn ($item) => $item->order->shipment?->biteship_order_id)->filter()->all();

        return count(array_diff($createdIds, $label['order_ids'])) > 0;
    }

    private function safeLabelUrl(mixed $url): bool
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach (config('biteship.label_hosts') as $allowed) {
            $allowed = strtolower(ltrim($allowed, '.'));
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }
}
