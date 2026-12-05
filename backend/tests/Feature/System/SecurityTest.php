<?php

namespace Tests\Feature\System;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_api_route_except_health_and_login_requires_sign_in(): void
    {
        $public = ['api/v1/health', 'api/v1/auth/login'];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || in_array($uri, $public, true)) {
                continue;
            }
            $checked++;
            $this->assertContains('auth:sanctum', $route->gatherMiddleware(), "{$uri} must require authentication");

            // And an anonymous request is refused (placeholders filled with 1).
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            $path = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);
            $status = $this->json($method, $path)->getStatusCode();
            $this->assertContains($status, [401, 419], "{$method} {$path} answered {$status} without sign-in");
        }
        $this->assertGreaterThan(60, $checked);
    }

    public function test_api_responses_forbid_framing_and_caching(): void
    {
        $res = $this->getJson('/api/v1/health');
        $res->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
        $res->assertHeader('X-Frame-Options', 'DENY');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_webhook_route_is_public_but_signed(): void
    {
        $this->postJson('/webhooks/whatsapp', ['object' => 'whatsapp_business_account'])->assertStatus(401);
    }

    public function test_errors_do_not_leak_details_in_production(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/v1/__boom', fn () => throw new \RuntimeException('secret detail'))->middleware('api');
        $res = $this->getJson('/api/v1/__boom');
        $res->assertStatus(500);
        $this->assertStringNotContainsString('secret detail', $res->getContent());
    }
}
