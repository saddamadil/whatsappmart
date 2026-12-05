<?php

namespace App\Providers;

use App\Models\ContactGroup;
use App\Models\ContactImport;
use App\Models\Suppression;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // IP-wide ceiling on login attempts (per-email limits live in AuthController).
        RateLimiter::for('auth-ip', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));
        // Meta sends status bursts during campaigns (up to 3 events per message); nginx caps floods earlier.
        RateLimiter::for('campaign-launch', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('inbox-reply', fn (Request $request) => Limit::perMinute(30)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(60000)->by($request->ip()));

        // Route parameters that do not match their model class name.
        Route::model('import', ContactImport::class);
        Route::model('group', ContactGroup::class);
        Route::model('suppression', Suppression::class);
        Route::model('account', WhatsAppAccount::class);
        Route::model('template', WhatsAppTemplate::class);

        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());
    }
}
