<?php

namespace App\Jobs;

use App\Models\WhatsAppAccount;
use App\Services\WhatsApp\AccountManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshWhatsAppAccountJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function __construct(public int $accountId) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public function handle(AccountManager $accounts): void
    {
        if ($account = WhatsAppAccount::with('credential')->find($this->accountId)) {
            $accounts->refresh($account);
        }
    }
}
