<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fopen(string $path, string $mode): mixed
    {
        $handle = \fopen($path, $mode);
        if (\is_resource($handle)) {
            $GLOBALS['opens']++;
        }
        return $handle;
    }

    function fclose($handle): bool
    {
        $GLOBALS['closes']++;
        $closed = \fclose($handle);
        if ($GLOBALS['failClose']) {
            throw new \ErrorException('Simulated close failure.');
        }
        return $closed;
    }

    function fseek($handle, int $offset, int $whence): int
    {
        if ($GLOBALS['failSeek']) {
            return -1;
        }
        return \fseek($handle, $offset, $whence);
    }
}
namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    use Componenta\Stdlib\FileReader;
    use Componenta\Stdlib\Exception\FileLineSizeLimitException;
    use Componenta\Stdlib\Exception\FileReadException;
    use Componenta\Stdlib\Exception\FileCloseException;

    $GLOBALS['opens'] = 0;
    $GLOBALS['closes'] = 0;
    $GLOBALS['failClose'] = false;
    $GLOBALS['failSeek'] = false;
    $path = $_SERVER['argv'][1];
    $warnings = 0;
    $handler = static function () use (&$warnings): bool {
        $warnings++;
        return true;
    };
    set_error_handler($handler);
    try {
        $chunks = FileReader::readChunks($path, 3);
        $lines = FileReader::readLines($path);
        if ($GLOBALS['opens'] !== 0) {
            throw new LogicException('The iterators must not open a file eagerly.');
        }
        foreach ($chunks as $chunk) {
            if ($chunk !== "aa\n") {
                throw new LogicException('Unexpected chunk.');
            }
            trigger_error('Caller warning while suspended.', E_USER_WARNING);
            break;
        }
        if ($lines->current() !== "aa\n") {
            throw new LogicException('Unexpected first line.');
        }
        $previous = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if ($previous !== $handler || $warnings !== 1 || $GLOBALS['opens'] !== 2 || $GLOBALS['closes'] !== 0) {
            throw new LogicException('Unexpected handler or lazy ownership.');
        }
        if (FileReader::readPrefix($path, 2) !== 'aa' || $GLOBALS['closes'] !== 1) {
            throw new LogicException('An independent synchronous read must close its own handle.');
        }
        unset($chunks);
        if ($GLOBALS['closes'] !== 2) {
            throw new LogicException('Destroying a suspended iterator must close its handle.');
        }
        $lines->next();
        if ($lines->current() !== "bb\n") {
            throw new LogicException('Interleaved reads affected another iterator.');
        }
        $error = new LogicException('Caller cancelled the generator.');
        try {
            $lines->throw($error);
            throw new LogicException('Expected caller error.');
        } catch (LogicException $caught) {
            if ($caught !== $error || $GLOBALS['closes'] !== 3) {
                throw new LogicException('Original error or cleanup was lost.', previous: $caught);
            }
        }

        $GLOBALS['failSeek'] = true;
        try {
            FileReader::readTail($path, 2);
            throw new LogicException('Expected seek failure.');
        } catch (FileReadException $caught) {
            if (!str_contains($caught->getMessage(), 'seek') || $GLOBALS['closes'] !== 4) {
                throw new LogicException('Seek failure did not close its handle.', previous: $caught);
            }
        }
        $GLOBALS['failSeek'] = false;

        $GLOBALS['failClose'] = true;
        try {
            iterator_to_array(FileReader::readLines($path, maxLineBytes: 2));
            throw new LogicException('Expected combined line and close failure.');
        } catch (FileReadException $caught) {
            if (!$caught->readFailure instanceof FileLineSizeLimitException
                || !$caught->getPrevious() instanceof ErrorException || $GLOBALS['closes'] !== 5) {
                throw new LogicException('Both failures must remain available.', previous: $caught);
            }
        }
        foreach (['readChunks', 'readLines'] as $method) {
            try {
                iterator_to_array(FileReader::$method($path));
                throw new LogicException('Expected closing failure at exhaustion.');
            } catch (FileReadException $caught) {
                if (!$caught instanceof FileCloseException || $caught->readFailure !== null || !$caught->getPrevious() instanceof ErrorException) {
                    throw new LogicException('Wrong cause for close-only failure.', previous: $caught);
                }
            }

            $retained = FileReader::$method($path);
            if ($retained->current() === null) {
                throw new LogicException('Fixture must suspend after yielding data.');
            }
            try {
                unset($retained);
                throw new LogicException('Expected closing failure when releasing generator.');
            } catch (FileReadException $caught) {
                if (!$caught instanceof FileCloseException || $caught->readFailure !== null || !$caught->getPrevious() instanceof ErrorException) {
                    throw new LogicException('Wrong cause on generator destruction.', previous: $caught);
                }
            }
        }

        $previous = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if ($previous !== $handler || $GLOBALS['opens'] !== $GLOBALS['closes']) {
            throw new LogicException('Resource or handler leak.');
        }
        echo "Lifetime and cleanup verified.\n";
    } finally {
        restore_error_handler();
    }
}
