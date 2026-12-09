<?php

namespace Toniel\LaravelKeycloakSocialite\Tests\Feature;

use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Toniel\LaravelKeycloakSocialite\Support\SilentSso;
use Toniel\LaravelKeycloakSocialite\Tests\TestCase;

class ForceRedirectUrlTest extends TestCase
{
    public function test_interactive_login_ignores_intended_url_when_force_redirect_url_is_enabled(): void
    {
        config([
            'keycloak-socialite.redirect_url' => 'https://aiu-cms.grtech.com',
            'keycloak-socialite.force_redirect_url' => true,
        ]);

        $this->mockSocialiteUser('kc-force-1', 'force@grtech.com');

        $this->withSession(['url.intended' => 'https://aiu-alumni.grtech.com/events'])
            ->get('/auth/keycloak/callback')
            ->assertRedirect('https://aiu-cms.grtech.com');
    }

    public function test_silent_sso_still_honors_intended_url_when_force_redirect_url_is_enabled(): void
    {
        config([
            'keycloak-socialite.redirect_url' => 'https://aiu-cms.grtech.com',
            'keycloak-socialite.force_redirect_url' => true,
        ]);

        $this->mockSocialiteUser('kc-silent-1', 'silent@grtech.com');

        $this->withSession([
            SilentSso::SESSION_SILENT => true,
            'url.intended' => 'https://aiu-alumni.grtech.com/events',
        ])
            ->get('/auth/keycloak/callback')
            ->assertRedirect('https://aiu-alumni.grtech.com/events');
    }

    private function mockSocialiteUser(string $id, string $email): void
    {
        $socialiteUser = Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $socialiteUser->shouldReceive('getId')->andReturn($id);
        $socialiteUser->shouldReceive('getEmail')->andReturn($email);
        $socialiteUser->shouldReceive('getName')->andReturn('Test User');
        $socialiteUser->shouldReceive('getAvatar')->andReturn(null);
        $socialiteUser->accessTokenResponseBody = ['id_token' => 'eyJhbGciOiJub25lIn0.e30.sig'];

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($socialiteUser);
        Socialite::shouldReceive('driver')->with('keycloak')->andReturn($provider);
    }
}
