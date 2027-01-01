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
	 * @var list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     unique: bool
	 * }>
	 */
	public array $indexes;

	/**
	 * Create a table metadata definition.
	 *
	 * @param string|null $name Explicit physical table name.
	 *                          Null preserves the existing naming rules.
	 * @param string $comment Database table comment.
	 * @param string|null $collation Table collation.
	 *                               Null uses the framework default.
	 * @param array<array-key, mixed> $indexes Explicit index definitions.
	 */
	public function __construct(
		?string $name = null,
		string $comment = '',
		?string $collation = null,
		array $indexes = []
	) {
		OSqlCollation::assertValid($collation);

		$this->name = $name;
		$this->comment = $comment;
		$this->collation = $collation;
		$this->indexes = OSqlIndex::normalize($indexes);
	}
}
