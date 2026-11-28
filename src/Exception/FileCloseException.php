<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** Closing an owned handle failed, possibly while handling an earlier read failure. */
final class FileCloseException extends FileReadException {}
