<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** A requested shared file lock could not be acquired. */
final class FileLockException extends \RuntimeException implements FileExceptionInterface
{
    public function __construct(
        public readonly bool $wouldBlock = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $wouldBlock ? 'File lock would block.' : 'Unable to acquire shared file lock.',
            previous: $previous,
        );
    }
}
