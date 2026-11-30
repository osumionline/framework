<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Routing;

use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Routing\ORouteCandidateIndex;
use Osumi\OsumiFramework\Routing\OUrl;
use PHPUnit\Framework\TestCase;

final class ORouteCandidateIndexTest extends TestCase {
    /**
     * Reset the public route table before each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        ORoute::$routes = [];
    }

    /**
     * Restore an empty route table after each test.
     *
     * @return void
     */
    protected function tearDown(): void {
        ORoute::$routes = [];
        parent::tearDown();
    }

    /**
     * Check that exact literal routes have only their own candidate keys.
     *
     * @return void
     */
    public function testSimpleLiteralRoutesAreIndexedExactly(): void {
        $index = new ORouteCandidateIndex([
            ['url' => '/'],
            ['url' => '/users'],
            ['url' => '/users/new'],
            ['url' => '/api/v1_2-item']
        ]);

        self::assertSame([0], $index->getCandidateKeys('/'));
        self::assertSame([2], $index->getCandidateKeys('/users/new'));
        self::assertSame([3], $index->getCandidateKeys('/api/v1_2-item'));
        self::assertSame([], $index->getCandidateKeys('/missing'));
        self::assertSame([], $index->getCandidateKeys('/users/'));
    }

    /**
     * Keep dynamic and unusual patterns as candidates for the legacy matcher.
     *
     * @return void
     */
    public function testDynamicAndUnusualPatternsAreNotDiscarded(): void {
        $index = new ORouteCandidateIndex([
            ['url' => '/ordinary'],
            ['url' => '/:slug'],
            ['url' => '/files/*'],
            ['url' => '/file.txt'],
            ['url' => '/percent%20encoded'],
            ['url' => '/other']
        ]);

        self::assertSame(
            [1, 2, 3, 4],
            $index->getCandidateKeys('/unrelated')
        );
        self::assertSame(
            [0, 1, 2, 3, 4],
            $index->getCandidateKeys('/ordinary')
        );
    }

    /**
     * Keep original declaration order when literal and general paths alternate.
     *
     * @return void
     */
    public function testCandidateOrderPreservesOriginalPositions(): void {
        $index = new ORouteCandidateIndex([
            ['url' => '/target'],
            ['url' => '/:slug'],
            ['url' => '/other'],
            ['url' => '/target'],
            ['url' => '/files/*'],
            ['url' => '/target']
        ]);

        self::assertSame(
            [0, 1, 3, 4, 5],
            $index->getCandidateKeys('/target')
        );
    }

    /**
     * Preserve array iteration order when consumers replace public route keys.
     *
     * @return void
     */
    public function testSparseAndNonSequentialRouteKeysRetainOrder(): void {
        $index = new ORouteCandidateIndex([
            30 => ['url' => '/target'],
            10 => ['url' => '/:slug'],
            20 => ['url' => '/target']
        ]);

        self::assertSame(
            [30, 10, 20],
            $index->getCandidateKeys('/target')
        );
    }

    /**
     * Keep the legacy first-declared-route priority for the same HTTP method.
     *
     * @return void
     */
    public function testEarlierDynamicRouteStillWinsOverStaticRoute(): void {
        ORoute::get('/user/:id', 'App\\DynamicComponent');
        ORoute::get('/user/new', 'App\\StaticComponent');

        $result = (new OUrl('GET'))->process('/user/new');

        self::assertSame('App\\DynamicComponent', $result['component']);
        self::assertSame(['id' => 'new'], $result['params']);
    }

    /**
     * Keep the legacy first-declared-route priority when literal comes first.
     *
     * @return void
     */
    public function testEarlierStaticRouteStillWinsOverDynamicRoute(): void {
        ORoute::get('/user/new', 'App\\StaticComponent');
        ORoute::get('/user/:id', 'App\\DynamicComponent');

        $result = (new OUrl('GET'))->process('/user/new');

        self::assertSame('App\\StaticComponent', $result['component']);
        self::assertSame([], $result['params']);
    }

    /**
     * Keep method-specific priority over a previously matching URL.
     *
     * @return void
     */
    public function testMethodPriorityOverridesFirstUrlCandidate(): void {
        ORoute::get('/user/:id', 'App\\ReadComponent');
        ORoute::post('/user/new', 'App\\WriteComponent');

        $result = (new OUrl('POST'))->process('/user/new');

        self::assertSame('App\\WriteComponent', $result['component']);
        self::assertSame('POST', $result['component_method']);
    }

    /**
     * Keep the earliest URL fallback for unsupported methods and OPTIONS.
     *
     * @return void
     */
    public function testUnsupportedMethodsPreserveTheFirstUrlMatch(): void {
        ORoute::get('/user/:id', 'App\\ReadComponent');
        ORoute::post('/user/new', 'App\\WriteComponent');

        foreach (['OPTIONS', 'PATCH'] as $method) {
            $result = (new OUrl($method))->process('/user/new');

            self::assertTrue($result['res']);
            self::assertSame('App\\ReadComponent', $result['component']);
            self::assertSame('GET', $result['component_method']);
        }
    }

    /**
     * Preserve route metadata and each OUrl instance's route-table snapshot.
     *
     * @return void
     */
    public function testRouteMetadataAndSnapshotRemainUnchanged(): void {
        ORoute::get(
            '/target',
            'App\\OriginalComponent',
            ['before' => ['App\\AuthMiddleware']],
            'App\\MainLayout'
        );

        $old_url = new OUrl('GET');
        ORoute::$routes = [];
        ORoute::get('/target', 'App\\NewComponent');

        $old_result = $old_url->process('/target');
        $new_result = (new OUrl('GET'))->process('/target');

        self::assertSame('App\\OriginalComponent', $old_result['component']);
        self::assertSame('App\\MainLayout', $old_result['layout']);
        self::assertSame(
            ['App\\AuthMiddleware'],
            $old_result['middlewares']['before']
        );
        self::assertSame('App\\NewComponent', $new_result['component']);
    }

    /**
     * Preserve wildcard matching and the normalized result for nonexistent URLs.
     *
     * @return void
     */
    public function testWildcardAndUnknownUrlStillUseLegacyMatching(): void {
        ORoute::get('/files/*', 'App\\FilesComponent');
        ORoute::get('/health', 'App\\HealthComponent');

        $match = (new OUrl('GET'))->process('/files/a/b');
        $missing = (new OUrl('GET'))->process('/not-found');

        self::assertTrue($match['res']);
        self::assertSame('App\\FilesComponent', $match['component']);
        self::assertFalse($missing['res']);
        self::assertNull($missing['component']);
    }

    /**
     * Skip unrelated dynamic routes using their mandatory literal prefixes.
     *
     * @return void
     */
    public function testDynamicLiteralPrefixesFilterUnrelatedRoutes(): void {
        $index = new ORouteCandidateIndex([
            ['url' => '/api/users/:id'],
            ['url' => '/api/books/:id'],
            ['url' => '/api/users/:id/edit'],
            ['url' => '/api/orders/:id'],
            ['url' => '/:slug']
        ]);

        self::assertSame(
            [0, 2, 4],
            $index->getCandidateKeys('/api/users/42')
        );
        self::assertSame(
            [4],
            $index->getCandidateKeys('/unrelated')
        );
    }

    /**
     * Preserve wildcard and unusual syntax as candidates rather than guessing.
     *
     * @return void
     */
    public function testUnusualVariablePrefixesAreConservative(): void {
        $index = new ORouteCandidateIndex([
            ['url' => '/files/*/:id'],
            ['url' => '/file.:extension'],
            ['url' => '/items%20old/:id'],
            ['url' => '/safe/:id'],
            ['url' => '/safe/:id.json']
        ]);

        self::assertSame(
            [0, 1, 2],
            $index->getCandidateKeys('/unrelated')
        );
        self::assertSame(
            [0, 1, 2, 3, 4],
            $index->getCandidateKeys('/safe/42.json')
        );
    }

    /**
     * Ensure lazily iterated keys agree with materialized candidates.
     *
     * @return void
     */
    public function testLazyIteratorMatchesMaterializedCandidates(): void {
        $index = new ORouteCandidateIndex([
            8 => ['url' => '/users/42'],
            2 => ['url' => '/users/:id'],
            14 => ['url' => '/books/:id'],
            3 => ['url' => '/:slug'],
            1 => ['url' => '/users/42']
        ]);

        self::assertSame(
            [8, 2, 3, 1],
            iterator_to_array(
                $index->iterateCandidateKeys('/users/42'),
                false
            )
        );
        self::assertSame(
            [8, 2, 3, 1],
            $index->getCandidateKeys('/users/42')
        );
    }

    /**
     * Check that conservative filtering never drops a real legacy match.
     *
     * @return void
     */
    public function testCandidateFilterNeverDropsMatchedLegacyPatterns(): void {
        $patterns = [
            '/',
            '/health',
            '/users/:id',
            '/users/:id/edit',
            '/files/*',
            '/file.:extension',
            '/:slug',
            '/api/books/:id',
            '/hello-world'
        ];
        $urls = [
            '/',
            '/health',
            '/users/42',
            '/users/42/edit',
            '/users',
            '/files/a/b',
            '/file.txt',
            '/test',
            '/api/books/10',
            '/hello-world',
            '/missing'
        ];
        $routes = array_map(
            static fn (string $pattern): array => ['url' => $pattern],
            $patterns
        );
        $index = new ORouteCandidateIndex($routes);

        foreach ($urls as $url) {
            $candidates = $index->getCandidateKeys($url);
            foreach ($patterns as $key => $pattern) {
                if ((new \Osumi\OsumiFramework\Routing\ORouteCheck($pattern))
                    ->matchesUrl($url) !== null
                ) {
                    self::assertContains(
                        $key,
                        $candidates,
                        "A matching route was discarded: {$pattern} / {$url}"
                    );
                }
            }
        }
    }

    /**
     * Ensure the first registered route is still eligible without an index pass.
     *
     * @return void
     */
    public function testFirstRouteCanBeReturnedFromLazyIterator(): void {
        $routes = [['url' => '/health']];
        for ($i = 0; $i < 500; $i++) {
            $routes[] = ['url' => '/unrelated/' . $i];
        }
        $index = new ORouteCandidateIndex($routes);
        $iterator = $index->iterateCandidateKeys('/health');

        self::assertSame(0, $iterator->current());
    }
}
