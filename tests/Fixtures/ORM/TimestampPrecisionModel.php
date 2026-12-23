<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use DateTimeImmutable;

/**
 * ORM fixture combining explicit and inherited timestamp precisions.
 */
final class TimestampPrecisionModel extends OModel {
	private ?DateTimeImmutable $timestamp_for_test = null;
	private int $clock_reads = 0;

	#[OPK(type: OField::NUMBER, incr: true)]
	public ?int $id = null;

	#[OField(type: OField::TEXT, nullable: false)]
	public ?string $name = null;

	#[OField(
		type: OField::DATETIME,
		timestamp_precision: 6
	)]
	public ?string $processed_at = null;

	#[OField(type: OField::DATETIME)]
	public ?string $legacy_at = null;

	#[OField(
		type: OField::DATETIME,
		nullable: false,
		default: OField::CURRENT_TIMESTAMP,
		timestamp_precision: 3
	)]
	public ?string $received_at = null;

	#[OField(type: OField::DATE)]
	public ?string $event_date = null;

	#[OField(
		type: OField::DECIMAL,
		precision: 12,
		scale: 4
	)]
	public ?string $amount = null;

	#[OCreatedAt(
		comment: 'Creation timestamp.',
		timestamp_precision: 3
	)]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;

	#[ODeletedAt(timestamp_precision: 0)]
	public ?string $deleted_at = null;

	/**
	 * Override the current instant for deterministic persistence tests.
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
	 * Return the number of ORM clock reads.
	 *
	 * @return int Number of clock reads.
	 */
	public function getClockReadsForTest(): int {
		return $this->clock_reads;
	}

	/**
	 * Obtain a deterministic instant when configured for testing.
	 *
	 * @return DateTimeImmutable Current or fixed instant.
	 */
	protected function getOrmTimestampNow(): DateTimeImmutable {
		$this->clock_reads++;

		return $this->timestamp_for_test
			?? parent::getOrmTimestampNow();
	}

	/**
	 * Discard cached query rows between persistence contract tests.
	 *
	 * @return void
	 */
	public static function clearResultRowsForTest(): void {
		self::clearResultsCache();
	}
}
