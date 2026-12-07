<?php

namespace Toniel\LaravelKeycloakSocialite\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

class SessionTracker
{
    private const KEY_PREFIX = 'keycloak_socialite:sessions:';

    /**
     * Track an authenticated Laravel session ID for a Keycloak user (sub)
     * and optional Keycloak session ID (sid) so Backchannel Logout can
     * destroy sessions on Redis, file, memcached, and other non-DB drivers.
     */
    public static function track(?string $sub, string $sessionId, ?string $sid = null): void
    {
        if ($sessionId === '') {
            return;
        }

        $ttl = self::ttlSeconds();
        $cache = self::cache();

        if ($sub !== null && $sub !== '') {
            self::appendId($cache, self::subKey($sub), $sessionId, $ttl);
        }

        if ($sid !== null && $sid !== '') {
            self::appendId($cache, self::sidKey($sid), $sessionId, $ttl);
        }
    }

    /**
     * Retrieve and clear tracked Laravel session IDs for the given sub/sid.
     *
     * When `sid` has tracked session IDs, only those are returned (surgical
     * single-session logout); otherwise all tracked sessions for `sub` are returned.
     *
     * @return list<string>
     */
    public static function pullSessionIds(?string $sub, ?string $sid = null): array
    {
        $cache = self::cache();
        $ids = [];

        if ($sid !== null && $sid !== '') {
            $sidIds = self::normalizeIds($cache->pull(self::sidKey($sid), []));
            if ($sidIds !== []) {
                if ($sub !== null && $sub !== '') {
                    self::removeIds($cache, self::subKey($sub), $sidIds);
                }

                return $sidIds;
            }
        }

        if ($sub !== null && $sub !== '') {
            $ids = self::normalizeIds($cache->pull(self::subKey($sub), []));
        }

        return $ids;
    }

    /**
     * Extract the `sid` claim from a Keycloak JWT (e.g. id_token).
     */
    public static function extractSidFromJwt(?string $jwt): ?string
    {
        if (! is_string($jwt) || $jwt === '') {
            return null;
        }

        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($decoded === false) {
            return null;
        }

        $payload = json_decode($decoded, true);
        if (! is_array($payload)) {
            return null;
        }

        $sid = $payload['sid'] ?? null;

        return is_string($sid) && $sid !== '' ? $sid : null;
    }

    protected static function cache(): Repository
    {
        $store = config('session.store');
        if (is_string($store) && $store !== '') {
            return Cache::store($store);
        }

        if (config('session.driver') === 'redis' && is_array(config('cache.stores.redis'))) {
            return Cache::store('redis');
        }

        return Cache::store();
    }

    protected static function ttlSeconds(): int
    {
        $minutes = (int) config('session.lifetime', 120);

        return max(60, $minutes * 60);
    }

    protected static function subKey(string $sub): string
    {
        return self::KEY_PREFIX . 'sub:' . $sub;
    }

    protected static function sidKey(string $sid): string
    {
        return self::KEY_PREFIX . 'sid:' . $sid;
    }

    protected static function appendId(Repository $cache, string $key, string $sessionId, int $ttl): void
    {
        $existing = self::normalizeIds($cache->get($key, []));
        if (! in_array($sessionId, $existing, true)) {
            $existing[] = $sessionId;
        }

        $cache->put($key, $existing, $ttl);
    }

    /**
     * @param  list<string>  $toRemove
     */
    protected static function removeIds(Repository $cache, string $key, array $toRemove): void
    {
        $existing = self::normalizeIds($cache->get($key, []));
        if ($existing === []) {
            return;
        }

        $remaining = array_values(array_diff($existing, $toRemove));
        if ($remaining === []) {
            $cache->forget($key);
        } else {
            $cache->put($key, $remaining, self::ttlSeconds());
        }
    }

    /**
     * @return list<string>
     */
    protected static function normalizeIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $value,
            static fn ($item) => is_string($item) && $item !== '',
        )));
    }
}
