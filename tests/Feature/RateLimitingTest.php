<?php

namespace Toniel\LaravelKeycloakSocialite\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Toniel\LaravelKeycloakSocialite\Tests\TestCase;

class RateLimitingTest extends TestCase
{
    #[Test]
    public function it_attaches_throttle_middleware_to_sso_auth_routes_and_skips_logout_routes(): void
    {
        $routes = Route::getRoutes();

        foreach (['login.keycloak', 'login.keycloak.callback', 'login.keycloak.silent-check'] as $name) {
            $this->assertContains(
                'throttle:keycloak-sso',
                $routes->getByName($name)?->gatherMiddleware() ?? [],
                "Expected route [{$name}] to carry throttle:keycloak-sso middleware."
            );
        }

        foreach (['logout.keycloak', 'login.keycloak.backchannel-logout'] as $name) {
            $this->assertNotContains(
                'throttle:keycloak-sso',
                $routes->getByName($name)?->gatherMiddleware() ?? [],
                "Expected route [{$name}] not to carry throttle:keycloak-sso middleware."
            );
        }
    }

    #[Test]
    public function it_rate_limits_sso_redirect_after_max_attempts_per_ip(): void
    {
        $mockProvider = Mockery::mock(Provider::class);
        $mockProvider->shouldReceive('with')->andReturnSelf();
        $mockProvider->shouldReceive('redirect')->andReturn(redirect('https://auth.example.com/auth'));

        Socialite::shouldReceive('driver')->with('keycloak')->andReturn($mockProvider);

        for ($i = 0; $i < 15; $i++) {
            $this->get('/auth/keycloak')->assertRedirect('https://auth.example.com/auth');
        }

        $this->get('/auth/keycloak')->assertTooManyRequests();
    }
}
