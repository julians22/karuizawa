<?php

namespace App\Services\Crew;

use App\Domains\Auth\Models\User;
use App\Jobs\ProcessCrewShipmentBatch;
use App\Models\CrewShipmentBatch;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class IncomingOnlineOrders
{
    public function claim(User $actor, int $orderId): void
    {
        DB::transaction(function () use ($actor, $orderId) {
            $user = $this->lockCrew($actor);
            $order = Order::without('payments')->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $this->assertEligible($order, $user);
            $order->pic_id = $user->id;
            $order->save();
        });
    }

    public function createBatch(User $actor, array $ids): CrewShipmentBatch
    {
        $data = Validator::make(['order_ids' => $ids], [
            'order_ids' => ['required', 'array', 'min:1', 'max:10'],
            'order_ids.*' => ['required', 'integer', 'distinct'],
        ])->validate();
        $ids = $data['order_ids'];
        sort($ids);

        $batch = DB::transaction(function () use ($ids, $actor) {
            $user = $this->lockCrew($actor);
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

        return $batch;
    }

    private function lockCrew(User $actor): User
    {
        $user = User::without(['roles', 'permissions', 'store', 'personalData'])
            ->whereKey($actor->id)->lockForUpdate()->first();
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
}
