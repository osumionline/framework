<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Benchmarks\Fixtures;

use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;

/**
 * Shared ORM fixture compatible with both pre-S01 and post-S01 versions.
 */
final class BenchmarkTimestampRecord extends OModel {
    #[OPK(type: OField::NUMBER, incr: true)]
    public ?int $id = null;

    #[OField(type: OField::TEXT, nullable: false)]
    public ?string $name = null;

    #[OField(type: OField::DATETIME)]
    public ?string $event_at = null;

    #[OField(
        type: OField::DATETIME,
        nullable: false,
        default: OField::CURRENT_TIMESTAMP
    )]
    public ?string $received_at = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    #[ODeletedAt]
    public ?string $deleted_at = null;

    /**
     * Return the table used by the benchmark model.
     *
     * @return string Benchmark table name.
     */
    protected static function getTableName(): string {
        return 'orm_timestamp_benchmark';
    }
}
