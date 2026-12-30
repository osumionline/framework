<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use LogicException;

/**
 * SQL serialization rules for MariaDB schema comments.
 *
 * @internal
 */
final class OSqlComment {
	public const int COLUMN_MAX_LENGTH = 1024;
	public const int TABLE_MAX_LENGTH = 2048;

	private function __construct() {}

	/**
	 * Quote a schema comment without relying on SQL mode-dependent escaping.
	 *
	 * Comments must be representable by MariaDB metadata without losing
	 * information. Unsupported comments require externally managed DDL.
	 *
	 * @param string $comment Original comment.
	 * @param int $max_length Maximum number of Unicode code points.
	 * @param string $context Schema element described by the comment.
	 *
	 * @return string SQL string literal.
	 *
	 * @throws LogicException If the comment cannot be represented faithfully.
	 */
	public static function quote(string $comment, int $max_length, string $context): string {
		$length = preg_match_all('/./us', $comment);

		if ($length === false) {
			throw new LogicException("Cannot generate SQL for {$context}: comment must be valid UTF-8.");
		}

		if ($length > $max_length) {
			throw new LogicException(
				"Cannot generate SQL for {$context}: comment exceeds " .
					"the maximum of {$max_length} Unicode code points."
			);
		}

		if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $comment) === 1) {
			throw new LogicException(
				"Cannot generate SQL for {$context}: comment contains " .
					'unsupported supplementary Unicode characters.'
			);
		}

		if (str_contains($comment, '\\')) {
			throw new LogicException(
				"Cannot generate SQL for {$context}: comment contains " .
					'backslashes requiring SQL mode-dependent escaping.'
			);
		}

		if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{007F}-\x{009F}]/u', $comment) === 1) {
			throw new LogicException(
				"Cannot generate SQL for {$context}: comment contains " . 'unsupported control characters.'
			);
		}

		return "'" . str_replace("'", "''", $comment) . "'";
	}
}
