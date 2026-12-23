<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Timestamp;

use DateTimeImmutable;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * Native MariaDB fixture combining multiple timestamp precisions.
 */
final class Record extends OModel {
    private ?DateTimeImmutable $timestamp_for_test = null;

    #[OPK(type: OField::NUMBER, incr: true)]
    public ?int $id = null;

    #[OField(
        type: OField::TEXT,
        nullable: false,
        max: 64
    )]
    public ?string $label = null;

    #[OField(
        type: OField::DATETIME,
        timestamp_precision: 6
    )]
    public ?string $occurred_at = null;

    #[OField(type: OField::DATETIME)]
    public ?string $legacy_at = null;

    #[OField(
        type: OField::DATETIME,
        nullable: false,
        default: OField::CURRENT_TIMESTAMP,
        timestamp_precision: 3
    )]
    public ?string $received_at = null;

    #[OCreatedAt(timestamp_precision: 3)]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    #[ODeletedAt(timestamp_precision: 3)]
    public ?string $deleted_at = null;

    /**
     * Resolve the physical integration test table.
     *
     * @return string Physical table name.
     */
    protected static function getTableName(): string {
        return 'orm_contract_timestamps';
    }

    /**
     * Override the current instant for deterministic integration testing.
     *
     * @param DateTimeImmutable $instant Fixed timestamp.
     *
     * @return void
     */
    public function setTimestampForTest(
        DateTimeImmutable $instant
    ): void {
        $this->timestamp_for_test = $instant;
    }

    /**
     * Obtain the fixed test instant or the real ORM clock.
     *
     * @return DateTimeImmutable Current timestamp.
     */
    protected function getOrmTimestampNow(): DateTimeImmutable {
        return $this->timestamp_for_test
            ?? parent::getOrmTimestampNow();
    }
}
