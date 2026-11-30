<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\DTO;

use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\DTO\ODTOField;
use Osumi\OsumiFramework\DTO\ODTOMetadataCache;
use Osumi\OsumiFramework\DTO\ODTOMetadataReader;
use Osumi\OsumiFramework\Web\ORequest;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CachedMetadataUserDTO extends ODTO {
    #[ODTOField(required: true)]
    public ?int $id = null;
}

final class CachedMetadataTokenDTO extends ODTO {
    #[ODTOField(header: 'X-Token')]
    public ?string $token = null;
}

final class CachedMetadataInvalidDTO extends ODTO {
    #[ODTOField]
    public int $id = 0;
}

final class ODTOMetadataCacheTest extends TestCase {
    /**
     * Isolate the cache from other tests.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        ODTOMetadataCache::clear();
    }

    /**
     * Leave no cached metadata after a test.
     *
     * @return void
     */
    protected function tearDown(): void {
        ODTOMetadataCache::clear();
        parent::tearDown();
    }

    /**
     * Inspect cached definitions for explicit cache-boundary assertions.
     *
     * @return array<string, array<array-key, mixed>> Cached entries.
     */
    private static function cacheEntries(): array {
        $property = new ReflectionProperty(
            ODTOMetadataCache::class,
            'definitions'
        );

        /** @var array<string, array<array-key, mixed>> $entries */
        $entries = $property->getValue();

        return $entries;
    }

    /**
     * Reuse the reader's validated metadata and support explicit clearing.
     *
     * @return void
     */
    public function testCacheReusesValidatedMetadataAndCanBeCleared(): void {
        $expected = ODTOMetadataReader::read(CachedMetadataUserDTO::class);

        self::assertSame($expected, ODTOMetadataCache::get(CachedMetadataUserDTO::class));
        self::assertSame($expected, ODTOMetadataCache::get(CachedMetadataUserDTO::class));
        self::assertCount(1, self::cacheEntries());

        ODTOMetadataCache::clear();
        self::assertSame([], self::cacheEntries());
        self::assertSame($expected, ODTOMetadataCache::get(CachedMetadataUserDTO::class));
    }

    /**
     * Protect the stored metadata against caller-side array modifications.
     *
     * @return void
     */
    public function testReturnedMetadataCannotPoisonCachedDefinitions(): void {
        $fields = ODTOMetadataCache::get(CachedMetadataUserDTO::class);
        $fields[0]['name'] = 'incorrect';
        $fields[] = $fields[0];

        self::assertSame(
            ODTOMetadataReader::read(CachedMetadataUserDTO::class),
            ODTOMetadataCache::get(CachedMetadataUserDTO::class)
        );
        self::assertCount(1, self::cacheEntries());
    }

    /**
     * Keep definitions for unrelated DTO classes in distinct cache entries.
     *
     * @return void
     */
    public function testClassEntriesRemainIndependent(): void {
        $user_fields = ODTOMetadataCache::get(CachedMetadataUserDTO::class);
        $token_fields = ODTOMetadataCache::get(CachedMetadataTokenDTO::class);

        self::assertSame('id', $user_fields[0]['name']);
        self::assertSame('token', $token_fields[0]['name']);
        self::assertCount(2, self::cacheEntries());
    }

    /**
     * Never store an invalid DTO declaration after its validation fails.
     *
     * @return void
     */
    public function testInvalidMetadataIsNotCached(): void {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                ODTOMetadataCache::get(CachedMetadataInvalidDTO::class);
                self::fail('Invalid DTO field should have been rejected.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('must be nullable', $exception->getMessage());
            }
        }

        self::assertSame([], self::cacheEntries());
    }

    /**
     * Bound the retained definitions in long-running processes and evict FIFO.
     *
     * @return void
     */
    public function testCacheEvictsOldestClassBeyondLimit(): void {
        for ($index = 0; $index < 257; $index++) {
            $alias = __NAMESPACE__ . '\\CachedMetadataAlias' . $index;

            if (!class_exists($alias, false)) {
                self::assertTrue(class_alias(CachedMetadataUserDTO::class, $alias, false));
            }

            self::assertCount(1, ODTOMetadataCache::get($alias));
        }

        $entries = self::cacheEntries();
        self::assertCount(256, $entries);
        self::assertArrayNotHasKey(__NAMESPACE__ . '\\CachedMetadataAlias0', $entries);
        self::assertArrayHasKey(__NAMESPACE__ . '\\CachedMetadataAlias256', $entries);
    }

    /**
     * Reuse class metadata without reusing values from an earlier request.
     *
     * @return void
     */
    public function testDtoInstancesKeepRequestValuesIndependent(): void {
        $first = new CachedMetadataUserDTO(
            new ORequest([
                'method' => 'POST',
                'headers' => [],
                'params' => ['id' => '12']
            ])
        );
        $second = new CachedMetadataUserDTO(
            new ORequest([
                'method' => 'POST',
                'headers' => [],
                'params' => ['id' => '39']
            ])
        );

        self::assertTrue($first->isValid());
        self::assertTrue($second->isValid());
        self::assertSame(12, $first->id);
        self::assertSame(39, $second->id);
        self::assertCount(1, self::cacheEntries());
    }
}
