<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_the_single_administrator(): void
    {
        $this->artisan('admin:create', ['--name' => 'Owner', '--email' => 'Owner@Example.com', '--password' => 'Str0ng-Passw0rd!'])
            ->assertSuccessful();

        $user = User::sole();
        $this->assertSame('owner@example.com', $user->email);
        $this->assertTrue(Hash::check('Str0ng-Passw0rd!', $user->password));
        $this->assertNotSame('Str0ng-Passw0rd!', $user->password);
    }

    public function test_refuses_a_second_administrator(): void
    {
        User::factory()->create();

        $this->artisan('admin:create', ['--name' => 'B', '--email' => 'b@example.com', '--password' => 'Str0ng-Passw0rd!'])
            ->assertFailed();

        $this->assertSame(1, User::count());
    }

    public function test_rejects_weak_passwords(): void
    {
        $this->artisan('admin:create', ['--name' => 'Owner', '--email' => 'o@example.com', '--password' => 'password'])
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_reset_changes_the_existing_password(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->artisan('admin:create', ['--reset' => true, '--password' => 'N3w-Str0ng-Pass!'])->assertSuccessful();

        $this->assertTrue(Hash::check('N3w-Str0ng-Pass!', $user->fresh()->password));
        $this->assertTrue($user->fresh()->is_active);
    }
}
