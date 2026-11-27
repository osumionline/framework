<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Benchmarks;

use InvalidArgumentException;
use Osumi\OsumiFramework\Routing\ORoute;

/**
 * Build repeatable static or parameterized routing benchmark fixtures.
 */
final class RoutingScenarioFactory {
    private const int MIN_ROUTES = 3;
    private const int MAX_ROUTES = 1000;

    /**
     * Replace the registered routes with a deterministic benchmark fixture.
     *
     * @param int $route_count Exact number of routes to register.
     * @param bool $parameterized Whether every route should have an id parameter.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the route count is unsupported.
     */
    public static function populate(int $route_count, bool $parameterized): void {
        self::validateCount($route_count);

        ORoute::$routes = [];

        $component = self::expectedComponent($parameterized);

        for ($index = 0; $index < $route_count; $index++) {
            $url = $parameterized
                ? sprintf('/bench/route/%04d/:id', $index)
                : sprintf('/bench/route/%04d/42', $index);

            ORoute::get($url, $component);
        }
    }

    /**
     * Return equivalent first, middle, and last positions for a route table.
     *
     * @param int $route_count Exact number of routes in the table.
     *
     * @return array{first: int, middle: int, last: int} Zero-based positions.
     *
     * @throws InvalidArgumentException If the route count is unsupported.
     */
    public static function positions(int $route_count): array {
        self::validateCount($route_count);

        return [
            'first' => 0,
            'middle' => intdiv($route_count, 2),
            'last' => $route_count - 1
        ];
    }

    /**
     * Return a request URL matching a specific benchmark route position.
     *
     * @param int $index Zero-based route index.
     *
     * @return string URL that should match the corresponding registered route.
     *
     * @throws InvalidArgumentException If the index is outside the supported range.
     */
    public static function requestUrl(int $index): string {
        if ($index < 0 || $index >= self::MAX_ROUTES) {
            throw new InvalidArgumentException('Invalid benchmark route index.');
        }

        return sprintf('/bench/route/%04d/42', $index);
    }

    /**
     * Return the component identifier expected for a fixture type.
     *
     * @param bool $parameterized Whether the fixture uses parameterized routes.
     *
     * @return string Expected component identifier.
     */
    public static function expectedComponent(bool $parameterized): string {
        return $parameterized
            ? 'Bench\\ParameterizedComponent'
            : 'Bench\\StaticComponent';
    }

    /**
     * Ensure routing fixtures remain bounded and have distinct positions.
     *
     * @param int $route_count Number of routes to validate.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the count is outside the supported range.
     */
    private static function validateCount(int $route_count): void {
        if ($route_count < self::MIN_ROUTES || $route_count > self::MAX_ROUTES) {
            throw new InvalidArgumentException(
                'Benchmark route count must be between 3 and 1000.'
            );
        }
    }
}
