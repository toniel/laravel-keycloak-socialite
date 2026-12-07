<?php

namespace Toniel\LaravelKeycloakSocialite\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Toniel\LaravelKeycloakSocialite\Support\SessionTracker;

class HandleBackchannelLogoutController
{
    /**
     * Handle Keycloak Backchannel Logout.
     *
     * Keycloak sends a POST with a `logout_token` (JWT) when a user
     * logs out from any client in the realm. This endpoint:
     *
     * 1. Validates the logout_token (signature check optional — trusts Keycloak by network)
     * 2. Extracts `sub` (keycloak user ID) and/or `sid` (session ID)
     * 3. Destroys the matching local session(s)
     *
     * @see https://openid.net/specs/openid-connect-backchannel-1_0.html
     */
    public function __invoke(Request $request): Response
    {
        $logoutToken = $request->input('logout_token');

        if (! $logoutToken) {
            Log::warning('Backchannel logout: missing logout_token', [
                'content_type' => $request->header('Content-Type'),
                'body' => $request->getContent(),
                'all_input' => $request->all(),
            ]);
            return response('', 400);
        }

        // Decode the JWT payload (without full signature verification —
        // in production behind a firewall, Keycloak is trusted)
        $payload = $this->decodeJwtPayload($logoutToken);

        if (! $payload) {
            Log::warning('Backchannel logout: invalid logout_token format', [
                'token_length' => strlen($logoutToken),
                'token_start' => substr($logoutToken, 0, 50),
                'dot_count' => substr_count($logoutToken, '.'),
            ]);
            return response('', 400);
        }

        $sub = $payload['sub'] ?? null;       // Keycloak user ID
        $sid = $payload['sid'] ?? null;       // Keycloak session ID

        if (! $sub && ! $sid) {
            Log::warning('Backchannel logout: no sub or sid in token');
            return response('', 400);
        }

        Log::info('Backchannel logout received', ['sub' => $sub, 'sid' => $sid]);

        $this->destroyUserSessions($sub, $sid);

        // Keycloak expects 200 OK on success
        return response('', 200);
    }

    /**
     * Destroy all sessions for the given Keycloak user.
     */
    protected function destroyUserSessions(?string $sub, ?string $sid): void
    {
        $sessionDriver = config('session.driver');
        $userModelClass = config('keycloak-socialite.user_model', 'App\\Models\\User');

        $user = null;
        if ($sub) {
            $keycloakIdColumn = config('keycloak-socialite.columns.keycloak_id', 'keycloak_id');
            $user = $userModelClass::where($keycloakIdColumn, $sub)->first();
        }

        // Database session driver — delete session rows directly by user_id
        if ($sessionDriver === 'database') {
            if (! $user) {
                Log::debug('Backchannel logout: user not found locally', ['sub' => $sub]);

                return;
            }

            $table = config('session.table', 'sessions');
            $deleted = DB::table($table)->where('user_id', $user->id)->delete();

            $this->clearRememberToken($user);

            Log::info('Backchannel logout: destroyed sessions', [
                'driver' => $sessionDriver,
                'user_id' => $user->id,
                'email' => $user->email,
                'sessions_deleted' => $deleted,
            ]);

            return;
        }

        // Redis, file, memcached, dynamodb, array — destroy tracked session IDs
        // via Laravel's configured SessionHandler (no full key scan required).
        $sessionIds = SessionTracker::pullSessionIds($sub, $sid);
        $destroyed = 0;

        if ($sessionIds !== []) {
            $handler = Session::getHandler();

            foreach ($sessionIds as $sessionId) {
                if ($handler->destroy($sessionId)) {
                    $destroyed++;
                }
            }
        }

        if ($user) {
            $this->clearRememberToken($user);
        }

        Log::info('Backchannel logout: destroyed tracked sessions', [
            'driver' => $sessionDriver,
            'sub' => $sub,
            'sid' => $sid,
            'user_id' => $user?->id,
            'sessions_deleted' => $destroyed,
        ]);
    }

    protected function clearRememberToken(object $user): void
    {
        if (method_exists($user, 'setRememberToken')) {
            $user->setRememberToken('');
            $user->save();
        }
    }

    /**
     * Decode JWT payload without signature verification.
     * (Keycloak is trusted — it's server-to-server behind firewall)
     */
    protected function decodeJwtPayload(string $jwt): ?array
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            return null;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'));

        if (! $payload) {
            return null;
        }

        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : null;
    }
}
