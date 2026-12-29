<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Exceptions;

/**
 * An INSERT was executed successfully, but its generated primary key
 * could not be recovered.
 *
 * This exception does not imply that the transaction was committed or
 * rolled back. The caller must determine the transaction outcome before
 * attempting another insertion.
 *
 * The affected model instance must not be used for further writes.
 */
final class OInsertIdentityException extends \RuntimeException {
}
