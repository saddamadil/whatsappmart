<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\WhatsApp\WebhookProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Processes one stored webhook event on the "webhooks" queue (separate workers from sending). */
class ProcessWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [5, 30, 120, 600];

    public function __construct(public int $eventId)
    {
        $this->onQueue('webhooks');
    }

    public function handle(WebhookProcessor $processor): void
    {
        $event = WebhookEvent::find($this->eventId);
        if (! $event || $event->processing_status === 'processed') {
            return;
        }
        $event->forceFill(['processing_status' => 'processing', 'attempts' => $event->attempts + 1])->save();
        $counts = $processor->handle($event->payload_json);
        $event->forceFill([
            'processing_status' => array_sum($counts) === 0 ? 'ignored' : 'processed',
            'processed_at' => now(),
            'error_message' => null,
        ])->save();
    }

    public function failed(?Throwable $e): void
    {
        WebhookEvent::whereKey($this->eventId)->update([
            'processing_status' => 'failed',
            'error_message' => mb_substr($e?->getMessage() ?? 'unknown', 0, 1000),
        ]);
    }
}
