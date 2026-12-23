<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * ORM fixture combining explicit and inherited timestamp precisions.
 */
final class TimestampPrecisionModel extends OModel {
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
}