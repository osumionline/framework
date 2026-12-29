<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Exceptions;

/**
 * Database-managed field values could not be refreshed.
 *
 * When the refresh follows a successful write, this exception does not
 * imply that the transaction was committed or rolled back.
 */
final class ODatabaseManagedRefreshException extends \RuntimeException {
	/**
	 * Create a database-managed field refresh exception.
	 *
	 * @param string $message Error description.
	 * @param bool $write_executed Whether the operation that triggered the
	 *                             refresh executed a successful write.
	 * @param \Throwable|null $previous Original failure.
	 */
	public function __construct(
		string $message,
		private readonly bool $write_executed = false,
		?\Throwable $previous = null
	) {
		parent::__construct($message, 0, $previous);
	}

	/**
	 * Determine whether a successful write preceded the failed refresh.
	 *
	 * @return bool Whether a write was executed successfully.
	 */
	public function wasWriteExecuted(): bool {
		return $this->write_executed;
	}
}
