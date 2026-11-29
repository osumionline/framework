<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Routing;

use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Routing\ORouteCheck;
use Osumi\OsumiFramework\Routing\ORouteMatcherCache;
use Osumi\OsumiFramework\Routing\OUrl;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ORouteMatcherCacheTest extends TestCase {
    /**
     * Isolate cached matchers and registered routes from other tests.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        ORoute::$routes = [];
        ORouteMatcherCache::clear();
    }

    /**
     * Leave the global route table and cache empty after each test.
     *
     * @return void
     */
    protected function tearDown(): void {
        ORoute::$routes = [];
        ORouteMatcherCache::clear();
        parent::tearDown();
    }

    /**
     * Verify cached route matching agrees with the existing matcher.
     *
     * @return void
     */
    public function testMatchesLegacyMatcherForStaticAndDynamicPatterns(): void {
        $cases = [
            ['/health', '/health'],
            ['/health', '/other'],
            ['/user/:slug', '/user/hello%20world'],
            ['/user/:slug', '/user/hello/extra'],
            ['/files/*', '/files/a/b'],
            ['/assets/logo.png', '/assets/logo.png']
        ];

        foreach ($cases as [$pattern, $url]) {
            $expected = (new ORouteCheck($pattern))->matchesUrl($url);

            self::assertSame(
                $expected,
                ORouteMatcherCache::matchesUrl($pattern, $url),
                "Route '{$pattern}' against '{$url}' differs."
            );
        }
    }

    /**
     * Verify repeated matches do not retain previous request parameters.
     *
     * @return void
     */
    public function testRepeatedPatternUsesCurrentUrlParameters(): void {
        self::assertSame(
            ['slug' => 'first'],
            ORouteMatcherCache::matchesUrl('/user/:slug', '/user/first')
        );

        self::assertSame(
            ['slug' => 'hello world'],
            ORouteMatcherCache::matchesUrl('/user/:slug', '/user/hello%20world')
        );

        self::assertNull(
            ORouteMatcherCache::matchesUrl('/user/:slug', '/different/42')
        );
    }

    /**
     * Verify the existing exact-method priority is preserved when sharing a pattern.
     *
     * @return void
     */
    public function testMethodPriorityRemainsUnchanged(): void {
        ORoute::get('/shared', 'App\\ReadComponent');
        ORoute::post('/shared', 'App\\WriteComponent');

        $post = (new OUrl('POST'))->process('/shared');
        $get = (new OUrl('GET'))->process('/shared');

        self::assertSame('App\\WriteComponent', $post['component']);
        self::assertSame('POST', $post['component_method']);
        self::assertSame('App\\ReadComponent', $get['component']);
        self::assertSame('GET', $get['component_method']);
    }

    /**
     * Verify 405 and OPTIONS continue falling back to the first URL match.
     *
     * @return void
     */
    public function testUnsupportedMethodFallbackRemainsUnchanged(): void {
        ORoute::get('/shared', 'App\\ReadComponent');
        ORoute::post('/shared', 'App\\WriteComponent');

        foreach (['PATCH', 'OPTIONS'] as $method) {
            $result = (new OUrl($method))->process('/shared');

            self::assertTrue($result['res']);
            self::assertSame('App\\ReadComponent', $result['component']);
            self::assertSame('GET', $result['component_method']);
        }
    }

    /**
     * Verify route-table replacements are observed and never served from metadata cache.
     *
     * @return void
     */
    public function testRouteReplacementDoesNotReuseOldComponent(): void {
        ORoute::get('/shared', 'App\\OldComponent');
        self::assertSame(
            'App\\OldComponent',
            (new OUrl('GET'))->process('/shared')['component']
        );

        ORoute::$routes = [];
        ORoute::get('/shared', 'App\\NewComponent');

        self::assertSame(
            'App\\NewComponent',
            (new OUrl('GET'))->process('/shared')['component']
        );
    }

    /**
     * Verify that long-lived processes never retain an unbounded number of patterns.
     *
     * @return void
     */
    public function testCacheRetainsAtMost1024Patterns(): void {
        for ($index = 0; $index < 1030; $index++) {
            $pattern = '/cached/' . $index;
            self::assertSame(
                [],
                ORouteMatcherCache::matchesUrl($pattern, $pattern)
            );
        }

        $property = new ReflectionProperty(
            ORouteMatcherCache::class,
            'matchers'
        );
        $matchers = $property->getValue();

        self::assertIsArray($matchers);
        self::assertCount(1024, $matchers);
    }

    /**
     * Verify cache clearing does not change the results of subsequent matches.
     *
     * @return void
     */
    public function testClearAllowsFreshCompilation(): void {
        self::assertSame(
            [],
            ORouteMatcherCache::matchesUrl('/health', '/health')
        );

        ORouteMatcherCache::clear();

        self::assertSame(
            [],
            ORouteMatcherCache::matchesUrl('/health', '/health')
        );
    }
}
