<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fread($handle, int $length): string|false
    {
        if ($length < 1 || $length > 65536) {
            throw new \LogicException('Invalid native read size.');
        }
        return \fread($handle, min($length, 7));
    }

    function feof($handle): bool
    {
        if ($GLOBALS['failEof']) {
            throw new \ErrorException('Simulated EOF check failure.');
        }
        return \feof($handle);
    }
}
namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    use Componenta\Stdlib\Exception\FileReadException;
    use Componenta\Stdlib\FileReader;

    $GLOBALS['failEof'] = false;
    $path = $_SERVER['argv'][1];
    $bytes = file_get_contents($path);
    if ($bytes === false) {
        throw new LogicException('Could not read control data.');
    }
    foreach ([1, 3, 7, 8, 11, 31, 64, 8191, 8192, 8193, 65536] as $size) {
        $expected = str_split($bytes, $size);
        $actual = iterator_to_array(FileReader::readChunks($path, $size, strlen($bytes)));
        if ($actual !== $expected) {
            throw new LogicException('Short reads changed logical chunks.');
        }
    }
    if (FileReader::read($path) !== $bytes
        || FileReader::readPrefix($path, 8) !== substr($bytes, 0, 8)
        || FileReader::readRange($path, 4, 10) !== substr($bytes, 4, 10)
        || FileReader::readTail($path, 12) !== substr($bytes, -12)
        || iterator_to_array(FileReader::readLines($path)) !== [...array_fill(0, 17, "abc\0\xff\r\n"), 'end']) {
        throw new LogicException('Short reads changed content.');
    }

    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        $iterator = FileReader::readChunks($path, 7);
        if ($iterator->current() !== substr($bytes, 0, 7)) {
            throw new LogicException('Unexpected first chunk.');
        }
        // This fault is observed on the next native acquisition, not on
        // delivery of bytes already buffered within the byte limit.
        $GLOBALS['failEof'] = true;
        try {
            while ($iterator->valid()) {
                $iterator->next();
            }
            throw new LogicException('Expected EOF check failure.');
        } catch (FileReadException $error) {
            if (!$error->getPrevious() instanceof ErrorException
                || $error->getPrevious()->getMessage() !== 'Simulated EOF check failure.') {
                throw new LogicException('EOF cause was lost.', previous: $error);
            }
        }
        $previous = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        if ($previous !== $handler || $iterator->valid()) {
            throw new LogicException('EOF failure leaked handler or iterator state.');
        }
        echo "Short reads and EOF failure verified.\n";
    } finally {
        restore_error_handler();
    }
}
