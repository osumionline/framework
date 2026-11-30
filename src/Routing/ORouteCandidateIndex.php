<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Routing;

use Generator;

/**
 * Select possible route matches without compiling unrelated patterns.
 *
 * The route-table snapshot is retained in declaration order, but candidates
 * are yielded lazily. This lets OUrl stop on its first method match without
 * paying a full-table indexing cost on every request.
 *
 * Only simple literal URLs and mandatory literal prefixes preceding a colon
 * variable are filtered. Every ambiguous route is passed to ORouteCheck.
 *
 * @internal
 */
final class ORouteCandidateIndex {
    private const string SIMPLE_LITERAL_PATTERN =
        '~^/(?:[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)?$~D';

    private const string REQUIRED_VARIABLE_PREFIX_PATTERN =
        '~^/(?:[A-Za-z0-9_-]+/)+$~D';

    /** @var array<int|string, array{url: string}> */
    private readonly array $routes;

    /**
     * Retain the route-table snapshot without an eager indexing pass.
     *
     * @param array<int|string, array{url: string}> $routes Registered routes.
     */
    public function __construct(array $routes) {
        $this->routes = $routes;
    }

    /**
     * Yield potentially matching keys in original declaration order.
     *
     * The URL is not normalized here. That remains OUrl's responsibility.
     * No route is rejected unless simple literal matching or a mandatory
     * prefix proves that its legacy matcher cannot accept the URL.
     *
     * @param string $url Request URL path.
     *
     * @return Generator<int, int|string, mixed, void> Candidate keys.
     */
    public function iterateCandidateKeys(string $url): Generator {
        foreach ($this->routes as $key => $route) {
            $pattern = $route['url'] ?? null;

            if (
                !is_string($pattern) ||
                self::mightMatch($pattern, $url)
            ) {
                yield $key;
            }
        }
    }

    /**
     * Materialize all possible candidate keys for inspection and tests.
     *
     * OUrl should use iterateCandidateKeys() to avoid scanning routes after
     * finding the first matching method.
     *
     * @param string $url Requested URL path.
     *
     * @return list<int|string> Candidate keys in declaration order.
     */
    public function getCandidateKeys(string $url): array {
        return iterator_to_array(
            $this->iterateCandidateKeys($url),
            false
        );
    }

    /**
     * Determine whether a registered route can match the supplied URL.
     *
     * A colon is considered a variable boundary only when it follows a
     * slash-delimited ASCII literal prefix. Routes containing wildcards,
     * dots, encoded segments, or other syntax are kept unless a separate
     * prefix can be proven mandatory.
     *
     * @param string $pattern Registered route URL pattern.
     * @param string $url Requested URL path.
     *
     * @return bool True unless a mismatch can be proven safely.
     */
    private static function mightMatch(string $pattern, string $url): bool {
        if ($pattern === $url) {
            return true;
        }

        if (preg_match(self::SIMPLE_LITERAL_PATTERN, $pattern) === 1) {
            return false;
        }

        $colon_position = strpos($pattern, ':');
        if ($colon_position === false) {
            return true;
        }

        $prefix = substr($pattern, 0, $colon_position);
        if (
            preg_match(self::REQUIRED_VARIABLE_PREFIX_PATTERN, $prefix) !== 1
        ) {
            return true;
        }

        return str_starts_with($url, $prefix);
    }
}
