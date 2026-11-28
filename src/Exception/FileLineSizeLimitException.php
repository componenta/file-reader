<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** A line exceeds the explicitly supplied byte limit, including its terminator. */
final class FileLineSizeLimitException extends \RuntimeException implements FileExceptionInterface
{
    public function __construct(public readonly int $maxLineBytes)
    {
        parent::__construct('File line exceeds the byte limit.');
    }
}
