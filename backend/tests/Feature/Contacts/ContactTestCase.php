<?php

namespace Tests\Feature\Contacts;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class ContactTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['contacts.default_region' => 'US']);
        $this->admin = User::factory()->create(['password' => 'Correct-Horse-9!']);
        $this->actingAs($this->admin, 'web');
        // Same-origin SPA requests: Sanctum gives them a session (needed for password confirmation).
        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/contacts']);
    }

    protected function makeContact(string $phone, array $attrs = []): int
    {
        return $this->postJson('/api/v1/contacts', ['phone' => $phone] + $attrs)->assertCreated()->json('data.id');
    }
}
