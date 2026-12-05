<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CampaignController;
use App\Http\Controllers\Api\V1\ConsentController;
use App\Http\Controllers\Api\V1\ContactBulkController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\ContactExportController;
use App\Http\Controllers\Api\V1\ContactImportController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\CustomFieldController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\GroupController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SegmentController;
use App\Http\Controllers\Api\V1\SuppressionController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TemplateController;
use App\Http\Controllers\Api\V1\WhatsAppSettingsController;
use App\Http\Middleware\RequireRecentPassword;
use Illuminate\Support\Facades\Route;

/*
| All routes are versioned under /api/v1.
| Authentication: Sanctum SPA cookie sessions (stateful). There is no registration endpoint.
*/
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', HealthController::class)->name('health');

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware(['guest:web', 'throttle:auth-ip'])
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/confirm-password', [AuthController::class, 'confirmPassword'])->name('auth.confirm-password');

        Route::get('dashboard/stats', [DashboardController::class, 'stats'])->name('dashboard.stats');
        Route::get('dashboard/usage', [DashboardController::class, 'usage'])->name('dashboard.usage');
        Route::get('dashboard/campaign-performance', [DashboardController::class, 'campaignPerformance'])->name('dashboard.campaign-performance');

        // Contacts. Static paths come before {contact}.
        Route::get('contacts/export', ContactExportController::class)->middleware(RequireRecentPassword::class)->name('contacts.export');
        Route::get('contacts/facets', [ContactController::class, 'facets'])->name('contacts.facets');
        Route::post('contacts/bulk', ContactBulkController::class)->name('contacts.bulk');
        Route::get('contacts/imports', [ContactImportController::class, 'index'])->name('contacts.imports.index');
        Route::post('contacts/import', [ContactImportController::class, 'store'])->name('contacts.import.store');
        Route::get('contacts/import/{import}', [ContactImportController::class, 'show'])->name('contacts.import.show');
        Route::post('contacts/import/{import}/start', [ContactImportController::class, 'start'])->name('contacts.import.start');
        Route::get('contacts/import/{import}/status', [ContactImportController::class, 'status'])->name('contacts.import.status');
        Route::post('contacts/import/{import}/resume', [ContactImportController::class, 'resume'])->name('contacts.import.resume');
        Route::post('contacts/import/{import}/cancel', [ContactImportController::class, 'cancel'])->name('contacts.import.cancel');
        Route::get('contacts/import/{import}/report', [ContactImportController::class, 'report'])->name('contacts.import.report');

        Route::apiResource('contacts', ContactController::class)->whereNumber('contact');
        Route::post('contacts/{contact}/consents', [ConsentController::class, 'store'])->whereNumber('contact')->name('contacts.consents.store');

        Route::apiResource('groups', GroupController::class)->except('show');
        Route::post('groups/{group}/members', [GroupController::class, 'addMembers'])->name('groups.members.add');
        Route::delete('groups/{group}/members', [GroupController::class, 'removeMembers'])->name('groups.members.remove');

        Route::apiResource('tags', TagController::class)->except('show');
        Route::apiResource('custom-fields', CustomFieldController::class)->except('show')->parameters(['custom-fields' => 'customField']);
        Route::apiResource('suppressions', SuppressionController::class)->only(['index', 'store', 'destroy']);

        // WhatsApp connection (spec section 13: settings/whatsapp, connect, test, usage)
        Route::get('settings/whatsapp', [WhatsAppSettingsController::class, 'show'])->name('settings.whatsapp');
        Route::post('settings/whatsapp/connect', [WhatsAppSettingsController::class, 'connect'])->name('settings.whatsapp.connect');
        Route::post('settings/whatsapp/test', [WhatsAppSettingsController::class, 'test'])->name('settings.whatsapp.test');
        Route::get('settings/whatsapp/test/{message}', [WhatsAppSettingsController::class, 'testStatus'])->whereNumber('message')->name('settings.whatsapp.test-status');
        Route::patch('settings/whatsapp/{account}', [WhatsAppSettingsController::class, 'update'])->whereNumber('account')->name('settings.whatsapp.update');
        Route::post('settings/whatsapp/{account}/token', [WhatsAppSettingsController::class, 'replaceToken'])->whereNumber('account')->name('settings.whatsapp.token');
        Route::post('settings/whatsapp/{account}/refresh', [WhatsAppSettingsController::class, 'refresh'])->whereNumber('account')->name('settings.whatsapp.refresh');
        Route::delete('settings/whatsapp/{account}', [WhatsAppSettingsController::class, 'destroy'])->whereNumber('account')->name('settings.whatsapp.destroy');
        Route::get('system/status', [SystemController::class, 'status'])->name('system.status');
        Route::post('system/check', [SystemController::class, 'check'])->middleware('throttle:10,1')->name('system.check');
        Route::get('settings/usage', [WhatsAppSettingsController::class, 'usage'])->name('settings.usage');

        // Segments (spec section 8)
        Route::get('segments/fields', [SegmentController::class, 'fields'])->name('segments.fields');
        Route::post('segments/preview', [SegmentController::class, 'preview'])->name('segments.preview');
        Route::apiResource('segments', SegmentController::class)->whereNumber('segment');

        // Campaigns (spec section 10). Static paths come before {campaign}.
        Route::get('campaigns/options', [CampaignController::class, 'options'])->name('campaigns.options');
        Route::apiResource('campaigns', CampaignController::class)->whereNumber('campaign');
        Route::prefix('campaigns/{campaign}')->whereNumber('campaign')->name('campaigns.')->group(function () {
            Route::post('audience-preview', [CampaignController::class, 'audiencePreview'])->name('audience-preview');
            Route::post('preview', [CampaignController::class, 'preview'])->name('preview');
            Route::post('launch', [CampaignController::class, 'launch'])->middleware('throttle:campaign-launch')->name('launch');
            Route::post('pause', [CampaignController::class, 'pause'])->name('pause');
            Route::post('resume', [CampaignController::class, 'resume'])->name('resume');
            Route::post('cancel', [CampaignController::class, 'cancel'])->name('cancel');
            Route::post('duplicate', [CampaignController::class, 'duplicate'])->name('duplicate');
            Route::get('report', [CampaignController::class, 'report'])->name('report');
            Route::get('recipients', [CampaignController::class, 'recipients'])->name('recipients');
            Route::get('export', [CampaignController::class, 'export'])->middleware(RequireRecentPassword::class)->name('export');
        });

        // Inbox (spec section 13)
        Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->whereNumber('conversation')->name('conversations.show');
        Route::patch('conversations/{conversation}', [ConversationController::class, 'update'])->whereNumber('conversation')->name('conversations.update');
        Route::post('conversations/{conversation}/reply', [ConversationController::class, 'reply'])->whereNumber('conversation')->middleware('throttle:inbox-reply')->name('conversations.reply');

        // Message history and reports
        Route::get('messages/export', [MessageController::class, 'export'])->middleware(RequireRecentPassword::class)->name('messages.export');
        Route::get('messages', [MessageController::class, 'index'])->name('messages.index');
        Route::get('messages/{message}', [MessageController::class, 'show'])->whereNumber('message')->name('messages.show');
        Route::get('reports/overview', [ReportController::class, 'overview'])->name('reports.overview');
        Route::get('reports/export', [ReportController::class, 'export'])->name('reports.export');

        Route::get('templates', [TemplateController::class, 'index'])->name('templates.index');
        Route::post('templates/sync', [TemplateController::class, 'sync'])->name('templates.sync');
        Route::get('templates/{template}', [TemplateController::class, 'show'])->whereNumber('template')->name('templates.show');
    });
});
