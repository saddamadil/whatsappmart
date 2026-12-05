<?php

namespace App\Jobs;

use App\Models\SystemLog;
use App\Services\WhatsApp\StatusProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Re-applies a status whose message wasn't stored yet (Meta can report "sent" before our send
 * call has finished saving the message id). Retries for about 15 minutes, then logs it.
 */
class UpdateMessageStatusJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    public function __construct(public array $status)
    {
        $this->onQueue('webhooks');
    }

    public function handle(StatusProcessor $processor): void
    {
        if ($processor->apply($this->status)) {
            return;
        }
        if ($this->attempts() < $this->tries) {
            $this->release(min(120, 15 * $this->attempts()));

            return;
        }
        SystemLog::create(['level' => 'warning', 'event' => 'whatsapp.status_for_unknown_message', 'context_json' => $this->status]);
    }
}
