<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** Opening, inspecting, reading or closing a file failed. */
final class FileReadException extends \RuntimeException implements FileExceptionInterface
{
    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        /** An earlier failure, if closing the handle also failed. */
        public readonly ?\Throwable $readFailure = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
