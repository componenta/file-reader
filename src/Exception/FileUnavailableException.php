<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** The requested file cannot be resolved or accessed. */
final class FileUnavailableException extends \RuntimeException implements FileExceptionInterface
{
}
