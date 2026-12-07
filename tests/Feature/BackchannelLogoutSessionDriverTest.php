<?php

namespace Toniel\LaravelKeycloakSocialite\Tests\Feature;

use Illuminate\Support\Facades\Session;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Toniel\LaravelKeycloakSocialite\Support\SessionTracker;
use Toniel\LaravelKeycloakSocialite\Tests\Models\TestUser;
use Toniel\LaravelKeycloakSocialite\Tests\TestCase;

class BackchannelLogoutSessionDriverTest extends TestCase
{
    public function test_callback_tracks_session_and_backchannel_logout_destroys_session_on_non_database_driver(): void
    {
        config([
            'session.driver' => 'array',
            'cache.default' => 'array',
        ]);

        $idToken = $this->makeJwt(['sub' => 'kc-user-123', 'sid' => 'kc-sid-abc']);

        $socialiteUser = Mockery::mock(\Laravel\Socialite\Contracts\User::class);
        $socialiteUser->shouldReceive('getId')->andReturn('kc-user-123');
        $socialiteUser->shouldReceive('getEmail')->andReturn('toni@grtech.com');
        $socialiteUser->shouldReceive('getName')->andReturn('Toni Listiyo');
        $socialiteUser->shouldReceive('getAvatar')->andReturn(null);
        $socialiteUser->accessTokenResponseBody = ['id_token' => $idToken];

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($socialiteUser);
        Socialite::shouldReceive('driver')->with('keycloak')->andReturn($provider);

        $this->get('/auth/keycloak/callback')->assertRedirect('/dashboard');

        $trackedSessionId = session()->getId();
        $this->assertNotEmpty($trackedSessionId);

        // Write a sentinel value directly to the session handler so we can verify destroy() removes it
        $handler = Session::getHandler();
        $handler->write($trackedSessionId, serialize(['_token' => 'abc', 'login_web' => 1]));
        $this->assertNotSame('', $handler->read($trackedSessionId));

        $logoutToken = $this->makeJwt(['sub' => 'kc-user-123', 'sid' => 'kc-sid-abc']);

        $this->post('/auth/keycloak/backchannel-logout', [
            'logout_token' => $logoutToken,
        ])->assertOk();

        $this->assertSame('', $handler->read($trackedSessionId));
    }

    public function test_backchannel_logout_with_sid_only_destroys_matching_session(): void
    {
        config([
            'session.driver' => 'array',
            'cache.default' => 'array',
        ]);

        TestUser::create([
            'name' => 'Multi Device User',
            'email' => 'multi@grtech.com',
            'password' => bcrypt('secret'),
            'keycloak_id' => 'kc-multi-1',
        ]);

        $handler = Session::getHandler();
        $handler->write('sess-browser-1', 'payload-1');
        $handler->write('sess-browser-2', 'payload-2');

        SessionTracker::track('kc-multi-1', 'sess-browser-1', 'sid-1');
        SessionTracker::track('kc-multi-1', 'sess-browser-2', 'sid-2');

        $logoutToken = $this->makeJwt(['sub' => 'kc-multi-1', 'sid' => 'sid-1']);

        $this->post('/auth/keycloak/backchannel-logout', [
            'logout_token' => $logoutToken,
        ])->assertOk();

        $this->assertSame('', $handler->read('sess-browser-1'));
        $this->assertSame('payload-2', $handler->read('sess-browser-2'));
    }

    public function test_backchannel_logout_with_sub_only_destroys_all_tracked_sessions_and_clears_remember_token(): void
    {
        config([
            'session.driver' => 'array',
            'cache.default' => 'array',
        ]);

        $user = TestUser::create([
            'name' => 'Sub Only User',
            'email' => 'subonly@grtech.com',
            'password' => bcrypt('secret'),
            'keycloak_id' => 'kc-sub-only',
        ]);
        $user->setRememberToken('old-remember-token');
        $user->save();

        $handler = Session::getHandler();
        $handler->write('sess-a', 'payload-a');
        $handler->write('sess-b', 'payload-b');

        SessionTracker::track('kc-sub-only', 'sess-a', 'sid-a');
        SessionTracker::track('kc-sub-only', 'sess-b', 'sid-b');

        $logoutToken = $this->makeJwt(['sub' => 'kc-sub-only']);

        $this->post('/auth/keycloak/backchannel-logout', [
            'logout_token' => $logoutToken,
        ])->assertOk();

        $this->assertSame('', $handler->read('sess-a'));
        $this->assertSame('', $handler->read('sess-b'));
        $this->assertSame('', $user->fresh()->getRememberToken());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeJwt(array $payload): string
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'none', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $body = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');

        return "{$header}.{$body}.sig";
    }
}
