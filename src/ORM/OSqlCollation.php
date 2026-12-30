<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use InvalidArgumentException;

/**
 * Collation rules for MariaDB schema metadata.
 *
 * @internal
 */
final class OSqlCollation {
	public const string DEFAULT_COLLATION = 'utf8mb4_unicode_ci';

	private function __construct() {}

	/**
	 * Validate an optional utf8mb4 collation name.
	 *
	 * This validates the identifier without checking whether
	 * the collation is available on a particular database server.
	 *
	 * @param string|null $collation Declared collation.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException If the collation name is invalid.
	 */
	public static function assertValid(?string $collation): void {
		if ($collation === null) {
			return;
		}

		if (preg_match('/\Autf8mb4_[a-z0-9]+(?:_[a-z0-9]+)*\z/', $collation) !== 1) {
			throw new InvalidArgumentException("Invalid utf8mb4 collation '{$collation}'.");
		}
	}

	/**
	 * Determine whether a field type supports an explicit collation.
	 *
	 * JSON retains its own independent SQL representation
	 * and binary document comparison contract.
	 *
	 * @param string $field_type ORM field type.
	 *
	 * @return bool Whether a collation can be declared.
	 */
	public static function supportsFieldType(string $field_type): bool {
		return OTextType::isCharacterType($field_type) ||
			OTextType::isByteLimitedType($field_type) ||
			$field_type === OField::TEXT;
	}
}
