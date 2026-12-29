<?php

namespace Toniel\LaravelKeycloakSocialite\Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Toniel\LaravelKeycloakSocialite\Tests\TestCase;

class RateLimitingDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('keycloak-socialite.rate_limiting.enabled', false);
    }

    #[Test]
    public function it_omits_throttle_middleware_when_rate_limiting_is_disabled(): void
    {
        $routes = Route::getRoutes();

        foreach (['login.keycloak', 'login.keycloak.callback', 'login.keycloak.silent-check'] as $name) {
            $this->assertNotContains(
                'throttle:keycloak-sso',
                $routes->getByName($name)?->gatherMiddleware() ?? [],
                "Expected route [{$name}] not to carry throttle middleware when disabled."
            );
        }
    }
}
