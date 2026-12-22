<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
class ODeletedAt {
	public string $comment;
	public ?int $timestamp_precision;

	/**
	 * ODeletedAt constructor.
	 *
	 * @param string $comment Comment for the column.
	 * @param int|null $timestamp_precision Fractional-second precision.
	 *                                     Null inherits the ORM configuration.
	 *
	 * @throws \InvalidArgumentException If the precision is invalid.
	 */
	public function __construct(
		string $comment = '',
		?int $timestamp_precision = null
	) {
		if ($timestamp_precision !== null) {
			OTimestampPrecision::assertValid(
				$timestamp_precision
			);
		}

		$this->comment = $comment;
		$this->timestamp_precision = $timestamp_precision;
	}
}