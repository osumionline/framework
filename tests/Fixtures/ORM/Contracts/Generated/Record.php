<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Generated;

use DateTimeImmutable;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * Native MariaDB fixture containing generated and database-managed fields.
 */
final class Record extends OModel {
	private ?DateTimeImmutable $timestamp_for_test = null;

	#[OPK(type: OField::INT, incr: true)]
	public ?int $id = null;

	#[OField(type: OField::INT, nullable: false)]
	public ?int $quantity = null;

	#[OField(type: OField::DECIMAL, nullable: false, precision: 12, scale: 4)]
	public ?string $unit_price = null;

	#[OField(type: OField::VARCHAR, nullable: false, max: 64)]
	public ?string $label = null;

	#[OField(type: OField::INT, nullable: false, database_managed: true)]
	public ?int $managed_revision = null;

	#[OField(type: OField::DATETIME, nullable: false, timestamp_precision: 6, database_managed: true)]
	public ?string $managed_at = null;

	#[OCreatedAt(timestamp_precision: 3)]
	public ?string $created_at = null;

	#[OUpdatedAt(timestamp_precision: 3)]
	public ?string $updated_at = null;

	#[ODeletedAt(timestamp_precision: 3)]
	public ?string $deleted_at = null;

	#[OField(type: OField::INT, generated: OField::VIRTUAL)]
	public ?int $virtual_quantity = null;

	#[OField(type: OField::DECIMAL, precision: 22, scale: 4, generated: OField::STORED)]
	public ?string $stored_amount = null;

	#[OField(type: OField::VARCHAR, max: 128, generated: OField::VIRTUAL)]
	public ?string $virtual_label = null;

	#[OField(type: OField::BOOL, generated: OField::STORED)]
	public ?bool $stored_deleted = null;

	/**
	 * Resolve the physical integration test table.
	 *
	 * @return string Physical table name.
	 */
	protected static function getTableName(): string {
		return 'orm_contract_generated_records';
	}

	/**
	 * Override the current instant for deterministic integration testing.
	 *
	 * @param DateTimeImmutable $instant Fixed timestamp.
	 *
	 * @return void
	 */
	public function setTimestampForTest(DateTimeImmutable $instant): void {
		$this->timestamp_for_test = $instant;
	}

	/**
	 * Obtain the fixed test instant or the real ORM clock.
	 *
	 * @return DateTimeImmutable Current timestamp.
	 */
	protected function getOrmTimestampNow(): DateTimeImmutable {
		return $this->timestamp_for_test ?? parent::getOrmTimestampNow();
	}
}
