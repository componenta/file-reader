<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** A complete read would exceed the requested byte limit. */
final class FileSizeLimitException extends \RuntimeException implements FileExceptionInterface
{
    public function __construct(public readonly int $maxBytes)
    {
        parent::__construct('File exceeds the byte limit.');
    }
}
