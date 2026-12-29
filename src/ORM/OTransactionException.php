<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use RuntimeException;
use Throwable;

/**
 * A managed database transaction could not be completed.
 *
 * A transaction failure does not necessarily mean that its
 * writes were rolled back or that a commit did not occur.
 */
final class OTransactionException extends RuntimeException {
    /**
     * Create a transaction coordination exception.
     *
     * @param string $message Error description.
     * @param Throwable|null $previous Original failure.
     * @param Throwable|null $rollback_failure Additional cleanup failure.
     */
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        private readonly ?Throwable $rollback_failure = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Retrieve an additional failure that occurred while
     * attempting to roll back the transaction.
     *
     * @return Throwable|null Rollback failure, if any.
     */
    public function getRollbackFailure(): ?Throwable {
        return $this->rollback_failure;
    }
}
