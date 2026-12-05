<?php

namespace App\Jobs;

use App\Models\WhatsAppAccount;
use App\Services\WhatsApp\GraphException;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncTemplatesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public function __construct(public int $accountId) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(WhatsAppService $wa): void
    {
        $account = WhatsAppAccount::with('credential')->find($this->accountId);
        if (! $account || $account->connection_status !== 'connected') {
            return;
        }
        try {
            $wa->syncTemplates($account);
        } catch (GraphException $e) {
            $account->forceFill(['last_error' => 'Template sync: '.$e->friendly()])->save();
        }
    }
}
