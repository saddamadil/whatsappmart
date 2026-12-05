<?php

use App\Jobs\GenerateCampaignReportJob;
use App\Jobs\RefreshWhatsAppAccountJob;
use App\Jobs\SyncTemplatesJob;
use App\Models\Campaign;
use App\Models\WhatsAppAccount;
use Illuminate\Support\Facades\Schedule;

// Run by the scheduler container (php artisan schedule:work).

// Keep the live messaging limit, quality rating and health current (the campaign limiter relies on them).
Schedule::call(fn () => WhatsAppAccount::where('connection_status', 'connected')->pluck('id')
    ->each(fn ($id) => RefreshWhatsAppAccountJob::dispatch($id)))
    ->name('whatsapp:refresh-accounts')->everyFifteenMinutes()->withoutOverlapping();

// Template approvals also arrive by webhook; the hourly sync catches anything missed.
Schedule::call(fn () => WhatsAppAccount::where('connection_status', 'connected')->pluck('id')
    ->each(fn ($id) => SyncTemplatesJob::dispatch($id)))
    ->name('whatsapp:sync-templates')->hourly()->withoutOverlapping();

Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Campaign safety net: closes interrupted sends, re-queues lost jobs, finishes completed campaigns.
Schedule::command('campaigns:reconcile')->everyFiveMinutes()->withoutOverlapping();

// Delivery and read receipts keep arriving after a campaign ends: refresh final figures daily for 3 days.
Schedule::call(fn () => Campaign::whereNotNull('completed_at')->where('completed_at', '>=', now()->subDays(3))
    ->orWhere(fn ($q) => $q->whereNotNull('cancelled_at')->where('cancelled_at', '>=', now()->subDays(3)))
    ->pluck('id')->each(fn ($id) => GenerateCampaignReportJob::dispatch($id)))
    ->name('campaigns:refresh-reports')->dailyAt('02:17')->withoutOverlapping();

// Health checks with alerts (ALERT_EMAIL / ALERT_WEBHOOK_URL) when something starts failing or recovers.
Schedule::command('system:check')->everyFiveMinutes()->withoutOverlapping();
