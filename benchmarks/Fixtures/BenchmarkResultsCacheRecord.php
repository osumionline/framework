<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Benchmarks\Fixtures;

use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

final class BenchmarkResultsCacheRecord extends OModel {
    #[OPK(type: OField::NUMBER, incr: true)]
    public ?int $id = null;

    #[OField(type: OField::TEXT, nullable: false)]
    public ?string $name = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    /**
     * Return the table used by the benchmark model.
     *
     * @return string Benchmark table name.
     */
    protected static function getTableName(): string {
        return 'orm_results_cache_benchmark';
    }

    /**
     * Clear cached result rows without clearing model metadata.
     *
     * @return void
     */
    public static function resetResultsForBenchmark(): void {
        self::clearResultsCache();
    }

    /**
     * Return the number of retained result cache entries.
     *
     * @return int Number of cached entries.
     */
    public static function cachedEntryCountForBenchmark(): int {
        return count(self::$results_cache);
    }
}
