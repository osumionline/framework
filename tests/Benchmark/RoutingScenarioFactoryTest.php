<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use InvalidArgumentException;
use Osumi\OsumiFramework\Benchmarks\RoutingScenarioFactory;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Routing\OUrl;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/benchmarks/RoutingScenarioFactory.php';

final class RoutingScenarioFactoryTest extends TestCase {
    /**
     * Clear registered routes before each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        ORoute::$routes = [];
    }

    /**
     * Avoid leaking registered routes into other tests.
     *
     * @return void
     */
    protected function tearDown(): void {
        ORoute::$routes = [];
        parent::tearDown();
    }

    /**
     * Verify static scenarios have the requested size and resolvable positions.
     *
     * @return void
     */
    public function testRegistersStaticRoutesAtEquivalentPositions(): void {
        RoutingScenarioFactory::populate(10, false);

        self::assertCount(10, ORoute::$routes);

        foreach (RoutingScenarioFactory::positions(10) as $position => $index) {
            $url = RoutingScenarioFactory::requestUrl($index);
            $result = (new OUrl('GET'))->process($url);

            self::assertTrue($result['res'], $position);
            self::assertSame(
                'Bench\\StaticComponent',
                $result['component']
            );
        }

        self::assertSame(
            ['first' => 0, 'middle' => 5, 'last' => 9],
            RoutingScenarioFactory::positions(10)
        );
    }

    /**
     * Verify parameterized scenarios extract a valid route parameter.
     *
     * @return void
     */
    public function testRegistersParameterizedRoutes(): void {
        RoutingScenarioFactory::populate(10, true);

        self::assertCount(10, ORoute::$routes);

        foreach (RoutingScenarioFactory::positions(10) as $index) {
            $result = (new OUrl('GET'))->process(
                RoutingScenarioFactory::requestUrl($index)
            );

            self::assertTrue($result['res']);
            self::assertSame(
                'Bench\\ParameterizedComponent',
                $result['component']
            );
            self::assertSame('42', $result['params']['id']);
        }
    }

    /**
     * Verify benchmark route tables replace rather than accumulate routes.
     *
     * @return void
     */
    public function testReplacesPreviousRouteTable(): void {
        RoutingScenarioFactory::populate(10, false);
        RoutingScenarioFactory::populate(3, true);

        self::assertCount(3, ORoute::$routes);
        self::assertSame(
            '/bench/route/0000/:id',
            ORoute::$routes[0]['url']
        );
    }

    /**
     * Verify the missing URL does not resolve for either fixture type.
     *
     * @return void
     */
    public function testMissingUrlDoesNotMatch(): void {
        foreach ([false, true] as $parameterized) {
            RoutingScenarioFactory::populate(10, $parameterized);

            $result = (new OUrl('GET'))->process('/bench/not-found');

            self::assertFalse($result['res']);
        }
    }

    /**
     * Reject an unsupported number of routes.
     *
     * @return void
     */
    public function testRejectsTooFewRoutes(): void {
        $this->expectException(InvalidArgumentException::class);

        RoutingScenarioFactory::populate(2, false);
    }

    /**
     * Reject a route table that exceeds the supported benchmark limit.
     *
     * @return void
     */
    public function testRejectsTooManyRoutes(): void {
        $this->expectException(InvalidArgumentException::class);

        RoutingScenarioFactory::positions(1001);
    }

    /**
     * Reject invalid lookup indices.
     *
     * @return void
     */
    public function testRejectsNegativeIndex(): void {
        $this->expectException(InvalidArgumentException::class);

        RoutingScenarioFactory::requestUrl(-1);
    }
}
