<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Routing;

/**
 * Reuse compiled route patterns without caching route registrations.
 *
 * The cache key is the route pattern itself, not the HTTP method, component,
 * middlewares, or layout. This preserves OUrl's route-table snapshot and
 * declaration-order semantics even when ORoute::$routes is replaced.
 *
 * The FIFO capacity limits retained patterns in long-running PHP workers.
 *
 * @internal
 */
final class ORouteMatcherCache {
    private const int MAX_PATTERNS = 1024;

    /** @var array<string, ORouteCheck> */
    private static array $matchers = [];

    /**
     * Match a URL using a cached, compiled route pattern.
     *
     * Failed compilations are never cached. The returned parameters are newly
     * calculated on every call by ORouteCheck, so request data is not retained.
     *
     * @param string $pattern Registered route pattern.
     * @param string $url Requested URL path.
     *
     * @return array<array-key, mixed>|null Route parameters, or null on mismatch.
     *
     * @throws \InvalidArgumentException If the pattern cannot be compiled.
     * @throws \RuntimeException If the compiled regex cannot be evaluated.
     */
    public static function matchesUrl(string $pattern, string $url): ?array {
        if (!array_key_exists($pattern, self::$matchers)) {
            $matcher = new ORouteCheck($pattern);
            $matcher->compile();

            if (count(self::$matchers) >= self::MAX_PATTERNS) {
                array_shift(self::$matchers);
            }

            self::$matchers[$pattern] = $matcher;
        }

        return self::$matchers[$pattern]->matchesUrl($url);
    }

    /**
     * Discard all previously compiled patterns.
     *
     * This is optional because each cache entry is identified only by its
     * pattern text. It can be useful between isolated tests or CLI workloads.
     *
     * @return void
     */
    public static function clear(): void {
        self::$matchers = [];
    }
}
