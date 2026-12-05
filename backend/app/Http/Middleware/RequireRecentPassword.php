<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Sensitive actions (exports) need the password re-entered within the last 10 minutes. */
class RequireRecentPassword
{
    public const SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        $confirmedAt = $request->hasSession() ? (int) $request->session()->get('auth.password_confirmed_at', 0) : 0;

        if (time() - $confirmedAt > self::SECONDS) {
            return ApiResponse::error('Re-enter your password to continue.', 423);
        }

        return $next($request);
    }
}
