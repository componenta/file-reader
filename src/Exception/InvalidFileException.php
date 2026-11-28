<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** The supplied path or resolved file type is invalid. */
final class InvalidFileException extends \RuntimeException implements FileExceptionInterface
{
}
