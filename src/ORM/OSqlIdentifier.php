<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

/**
 * Identifier rules for explicit SQL schema metadata.
 *
 * @internal
 */
final class OSqlIdentifier {
	private function __construct() {}

	/**
	 * Check whether a value is a supported SQL identifier.
	 *
	 * @param mixed $value Candidate identifier.
	 *
	 * @return bool Whether the identifier is valid.
	 */
	public static function isValid(mixed $value): bool {
		return is_string($value) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $value) === 1;
	}
}
