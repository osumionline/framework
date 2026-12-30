<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class OTable {
	public ?string $name;
	public string $comment;
	public ?string $collation;

	/**
	 * Create a table metadata definition.
	 *
	 * @param string|null $name Explicit physical table name.
	 *                          Null preserves the existing naming rules.
	 * @param string $comment Database table comment.
	 * @param string|null $collation Table collation.
	 *                               Null uses the framework default.
	 */
	public function __construct(
		?string $name = null,
		string $comment = '',
		?string $collation = null
	) {
		OSqlCollation::assertValid($collation);

		$this->name = $name;
		$this->comment = $comment;
		$this->collation = $collation;
	}
}
