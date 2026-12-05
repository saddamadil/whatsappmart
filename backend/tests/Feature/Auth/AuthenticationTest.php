<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    /** Requests from the SPA carry its origin so Sanctum treats them as stateful (cookie session). */
    private array $spa = ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/login'];

    private function admin(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['email' => 'admin@example.com', 'password' => 'Correct-Horse-9!'], $attrs));
    }

    public function test_admin_can_log_in_and_session_is_established(): void
    {
        $user = $this->admin();

        $this->withHeaders($this->spa)
            ->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'Correct-Horse-9!'])
            ->assertOk()
            ->assertJsonPath('data.email', 'admin@example.com')
            ->assertJsonMissingPath('data.password');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'user_id' => $user->id]);

        $this->withHeaders($this->spa)->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_wrong_password_is_rejected_with_generic_message(): void
    {
        $this->admin();

        $this->withHeaders($this->spa)
            ->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'These credentials do not match an active administrator.');

        $this->assertGuest('web');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed']);
    }

    public function test_unknown_email_gets_the_same_message(): void
    {
        $this->withHeaders($this->spa)
            ->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'whatever'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'These credentials do not match an active administrator.');
    }

    public function test_disabled_admin_cannot_log_in(): void
    {
        $this->admin(['is_active' => false]);

        $this->withHeaders($this->spa)
            ->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'Correct-Horse-9!'])
            ->assertStatus(422);

        $this->assertGuest('web');
    }

    public function test_login_is_throttled_after_five_failures(): void
    {
        $this->admin();
        RateLimiter::clear('login:admin@example.com|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders($this->spa)
                ->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'bad'])
                ->assertStatus(422);
        }

        // Even the correct password is refused while locked out.
        $this->withHeaders($this->spa)
            ->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'Correct-Horse-9!'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->assertGuest('web');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_locked']);
    }

    public function test_validation_errors_are_returned_as_json(): void
    {
        $this->withHeaders($this->spa)->postJson('/api/v1/auth/login', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_protected_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('message', 'Unauthenticated.');
        $this->getJson('/api/v1/dashboard/stats')->assertStatus(401);
        $this->postJson('/api/v1/auth/logout')->assertStatus(401);
    }

    public function test_logout_ends_the_session(): void
    {
        $user = $this->admin();
        $this->actingAs($user, 'web');

        $this->withHeaders($this->spa)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertGuest('web');
        $this->assertSame(1, AuditLog::where('action', 'auth.logout')->count());
    }

    public function test_there_is_no_public_registration_endpoint(): void
    {
        $this->postJson('/api/v1/auth/register', ['email' => 'x@example.com', 'password' => 'Correct-Horse-9!'])->assertStatus(404);
        $this->postJson('/register')->assertStatus(404);
        $this->assertSame(0, User::count());
    }

    public function test_audit_log_never_stores_the_password(): void
    {
        $this->admin();
        $this->withHeaders($this->spa)->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'wrong-secret-xyz']);

        $this->assertStringNotContainsString('wrong-secret-xyz', AuditLog::query()->get()->toJson());
    }
}
