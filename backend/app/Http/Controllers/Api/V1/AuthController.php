<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireRecentPassword;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 300;

    public function __construct(private readonly AuditLogger $audit) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $key = $request->throttleKey();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);
            $this->audit->log('auth.login_locked', metadata: ['email' => $request->input('email')]);

            return ApiResponse::error("Too many login attempts. Try again in {$seconds} seconds.", 429)
                ->header('Retry-After', (string) $seconds);
        }

        $credentials = $request->only('email', 'password') + ['is_active' => true];

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $this->audit->log('auth.login_failed', metadata: ['email' => $request->input('email')]);

            // Same message for unknown email, wrong password and disabled account.
            return ApiResponse::error('These credentials do not match an active administrator.', 422, [
                'email' => ['These credentials do not match an active administrator.'],
            ]);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        $this->audit->log('auth.login', $user);

        return ApiResponse::ok($this->present($user));
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->audit->log('auth.logout', $user);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::ok(['logged_out' => true]);
    }

    /** Re-enter the password before sensitive actions (exports). Valid for 10 minutes. */
    public function confirmPassword(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        $key = 'confirm:'.$request->user()->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return ApiResponse::error('Too many attempts. Try again in a few minutes.', 429);
        }
        if (! Hash::check($request->input('password'), $request->user()->password)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);

            return ApiResponse::error('That password is not correct.', 422, ['password' => ['That password is not correct.']]);
        }

        RateLimiter::clear($key);
        $request->session()->passwordConfirmed();

        return ApiResponse::ok(['confirmed_until' => now()->addSeconds(RequireRecentPassword::SECONDS)->toIso8601String()]);
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->present($request->user()));
    }

    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }
}
