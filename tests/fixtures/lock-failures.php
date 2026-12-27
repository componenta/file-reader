<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fopen(string $path, string $mode): mixed
    {
        if ($GLOBALS['mode'] === 'open-false') {
            return false;
        }
        $handle = \fopen($path, $mode);
        if (\is_resource($handle)) {
            $GLOBALS['opened']++;
            $GLOBALS['inspected'] = 0;
        }
        return $handle;
    }

    function fstat($handle): array|false
    {
        $GLOBALS['inspected']++;
        if ($GLOBALS['mode'] === 'inspect-false') {
            return false;
        }
        if ($GLOBALS['mode'] === 'inspect' && $GLOBALS['inspected'] === 2) {
            throw new \ErrorException('Post-lock inspection failure.');
        }
        return \fstat($handle);
    }

    function flock($handle, int $operation, ?int &$wouldBlock = null): bool
    {
        $GLOBALS['locks']++;
        if ($GLOBALS['inspected'] !== 1) {
            throw new \LogicException('A regular handle must be inspected before locking.');
        }
        $wouldBlock = 0;
        return match ($GLOBALS['mode']) {
            'failure', 'double' => false,
            'busy' => (static function () use (&$wouldBlock): bool {
                $wouldBlock = 1;
                return false;
            })(),
            'warning' => throw new \ErrorException('Native lock warning.'),
            'defect' => throw $GLOBALS['defect'],
            default => \flock($handle, $operation, $wouldBlock),
        };
    }

    function fread($handle, int $length): string|false
    {
        if (!\in_array($GLOBALS['mode'], ['none', 'close-false', 'close-defect'], true)) {
            throw new \LogicException('Reading must not start after a failed lock or inspection.');
        }
        return \fread($handle, $length);
    }

    function fclose($handle): bool
    {
        $GLOBALS['closed']++;
        $closed = \fclose($handle);
        return match ($GLOBALS['mode']) {
            'double' => throw new \ErrorException('Close failure after lock failure.'),
            'close-false' => false,
            'close-defect' => throw $GLOBALS['defect'],
            default => $closed,
        };
    }
}

namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    use Componenta\Stdlib\Exception\FileExceptionInterface;
    use Componenta\Stdlib\Exception\FileCloseException;
    use Componenta\Stdlib\Exception\FileLockException;
    use Componenta\Stdlib\Exception\FileReadException;
    use Componenta\Stdlib\FileReader;
    use Componenta\Stdlib\FileReadLock;

    $GLOBALS['opened'] = 0;
    $GLOBALS['closed'] = 0;
    $GLOBALS['inspected'] = 0;
    $GLOBALS['locks'] = 0;
    $GLOBALS['mode'] = 'none';
    $GLOBALS['defect'] = new LogicException('Unexpected backend defect.');
    $path = $_SERVER['argv'][1];
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        if (FileReader::read($path) !== "a\nb\n" || $GLOBALS['locks'] !== 0) {
            throw new LogicException('Default reading must not invoke flock.');
        }

        foreach (['failure', 'busy', 'warning', 'defect', 'inspect', 'double', 'open-false', 'inspect-false', 'close-false', 'close-defect'] as $mode) {
            $GLOBALS['mode'] = $mode;
            try {
                FileReader::read($path, lock: FileReadLock::SharedNonBlocking);
                throw new LogicException('Expected failure: ' . $mode);
            } catch (Throwable $error) {
                $valid = match ($mode) {
                    'failure' => $error instanceof FileLockException && !$error->wouldBlock && $error->getPrevious() === null,
                    'busy' => $error instanceof FileLockException && $error->wouldBlock,
                    'warning' => $error instanceof FileLockException && !$error->wouldBlock && $error->getPrevious() instanceof ErrorException,
                    'defect', 'close-defect' => $error === $GLOBALS['defect'],
                    'inspect' => $error instanceof FileReadException && $error->getPrevious() instanceof ErrorException,
                    'open-false' => $error instanceof FileReadException && $error->getMessage() === 'Unable to open file.',
                    'inspect-false' => $error instanceof FileReadException && $error->getMessage() === 'Unable to inspect opened file.',
                    'close-false' => $error instanceof FileCloseException && $error->readFailure === null && $error->getPrevious() === null,
                    'double' => $error instanceof FileReadException && $error->readFailure instanceof FileLockException
                        && $error->getPrevious() instanceof ErrorException,
                };
                if (!$valid || (!in_array($mode, ['defect', 'close-defect'], true) && !$error instanceof FileExceptionInterface)) {
                    throw new LogicException('Unexpected failure contract: ' . $mode, previous: $error);
                }
            }
            if ($GLOBALS['opened'] !== $GLOBALS['closed']) {
                throw new LogicException('Leaked file handle: ' . $mode);
            }
            $previous = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            if ($previous !== $handler) {
                throw new LogicException('Leaked error handler: ' . $mode);
            }
            $writer = fopen($path, 'r+b');
            if ($writer === false) {
                throw new LogicException('Could not open writer probe.');
            }
            try {
                if (!flock($writer, LOCK_EX | LOCK_NB)) {
                    throw new LogicException('Leaked file lock: ' . $mode);
                }
            } finally {
                fclose($writer);
            }
        }
        echo "Lock failures verified.\n";
    } finally {
        restore_error_handler();
    }
}
