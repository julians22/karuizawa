<?php

namespace App\Jobs;

use App\Models\CrewShipmentBatch;
use App\Models\CrewShipmentBatchItem;
use App\Services\Shipping\BiteshipService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use JsonException;
use Throwable;

class ProcessCrewShipmentBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 480;
    protected string $labelAttempt;

    public function __construct(protected int $batchId, protected bool $labelsOnly = false)
    {
        $this->labelAttempt = (string) Str::uuid();
    }

    public function handle(BiteshipService $biteship): void
    {
        $from = $this->labelsOnly ? 'label_queued' : 'queued';
        $to = $this->labelsOnly ? 'label_creating' : 'processing';
        $changes = ['status' => $to];
        if ($this->labelsOnly) {
            $changes['label_attempt'] = $this->labelAttempt;
        }
        if (! CrewShipmentBatch::whereKey($this->batchId)->where('status', $from)->update($changes)) {
            return;
        }

        $batch = CrewShipmentBatch::findOrFail($this->batchId);

        if (! $this->labelsOnly) {
            foreach ($batch->items()->orderBy('id')->get() as $item) {
                if ($batch->fresh()->status !== 'processing') {
                    return;
                }
                if (! CrewShipmentBatchItem::whereKey($item->id)->where('status', 'queued')->update(['status' => 'sending'])) {
                    continue;
                }

                $shipmentId = $item->order()->without('payments')->firstOrFail()->shipment?->id;
                if (! $shipmentId) {
                    $item->update(['status' => 'failed', 'error' => 'Shipment record is missing.']);
                    continue;
                }

                (new CreateBiteshipShipmentJob($shipmentId, $item->id))->handle($biteship);
                $item->refresh();
                if ($item->status === 'sending') {
                    $item->update(['status' => 'unknown', 'error' => 'Shipment outcome is unknown. Contact an administrator to reconcile with Biteship.']);
                }
            }

            if ($batch->fresh()->status !== 'processing') {
                return;
            }
            if (! $batch->items()->where('status', 'created')->exists()) {
                $batch->update(['status' => 'finished', 'error' => 'No shipments were created. Review the order results.']);
                return;
            }

            $batch->update(['status' => 'label_queued']);
            self::dispatch($batch->id, true);

            return;
        }

        try {
            $items = $batch->items()->where('status', 'created')->with('order.shipment')->get();
            $ids = $items->map(fn ($item) => $item->order->shipment?->biteship_order_id)->filter()->values()->all();
            if (count($ids) !== $items->count() || count($ids) === 0) {
                throw new RuntimeException('A created shipment is missing its Biteship order ID.');
            }

            $response = $biteship->createBulkShippingLabels($ids);
            $label = $response['bulk_label'] ?? null;
            if (! ($response['success'] ?? false) || ! is_array($label) || empty($label['id'])
                || ! in_array($label['status'] ?? null, ['pending', 'processing', 'completed', 'failed'], true)) {
                throw new RuntimeException('Biteship returned an invalid bulk label response.');
            }

            CrewShipmentBatch::whereKey($batch->id)->where('status', 'label_creating')
                ->where('label_attempt', $this->labelAttempt)->update([
                'label_id' => $label['id'],
                'label_result' => json_encode($label, JSON_THROW_ON_ERROR),
                'status' => in_array($label['status'] ?? null, ['completed', 'failed'], true) ? 'finished' : 'label_pending',
                'error' => null,
            ]);
        } catch (HttpClientException|RuntimeException|JsonException $e) {
            Log::error('Bulk shipping label creation failed.', ['batch_id' => $batch->id, 'error_type' => $e::class]);
            CrewShipmentBatch::whereKey($batch->id)->where('status', 'label_creating')
                ->where('label_attempt', $this->labelAttempt)
                ->update(['status' => 'label_failed', 'error' => 'Label generation failed. Please retry.']);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Crew shipment batch failed.', ['batch_id' => $this->batchId, 'error' => $exception->getMessage()]);
        $batch = CrewShipmentBatch::find($this->batchId);
        if (! $batch) {
            return;
        }

        if ($this->labelsOnly) {
            CrewShipmentBatch::whereKey($batch->id)->where('status', 'label_creating')
                ->where('label_attempt', $this->labelAttempt)
                ->update(['status' => 'label_failed', 'error' => 'Label generation failed. Please retry.']);

            return;
        }
        if ($batch->status !== 'processing') {
            return;
        }

        $batch->items()->where('status', 'sending')->update([
            'status' => 'unknown',
            'error' => 'Shipment outcome is unknown. Contact an administrator to reconcile with Biteship.',
        ]);
        $batch->items()->where('status', 'queued')->update([
            'status' => 'failed',
            'error' => 'Shipment was not sent. Select the order again to retry.',
        ]);
        $batch->update([
            'status' => $batch->items()->where('status', 'created')->exists() ? 'label_failed' : 'finished',
            'error' => 'Batch processing failed. Review each order before retrying.',
        ]);
    }
}
