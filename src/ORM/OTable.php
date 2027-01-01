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
	 * @var list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     referenced_table: string,
	 *     referenced_columns: list<string>,
	 *     on_delete: string,
	 *     on_update: string
	 * }>
	 */
	public array $foreign_keys;

	/**
	 * Create a table metadata definition.
	 *
	 * @param string|null $name Explicit physical table name.
	 *                          Null preserves the existing naming rules.
	 * @param string $comment Database table comment.
	 * @param string|null $collation Table collation.
	 *                               Null uses the framework default.
	 * @param array<array-key, mixed> $indexes Explicit index definitions.
	 * @param array<array-key, mixed> $foreign_keys Explicit foreign key definitions.
	 */
	public function __construct(
		?string $name = null,
		string $comment = '',
		?string $collation = null,
		array $indexes = [],
		array $foreign_keys = []
	) {
		OSqlCollation::assertValid($collation);

		$this->name = $name;
		$this->comment = $comment;
		$this->collation = $collation;
		$this->indexes = OSqlIndex::normalize($indexes);
		$this->foreign_keys = OSqlForeignKey::normalize($foreign_keys);
	}
}
