<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    // Emulate the narrow-integer branch on a real file without allocating GiB.
    const PHP_INT_SIZE = 4;

    function fstat($handle): array|false
    {
        $stat = \fstat($handle);
        if ($stat !== false) {
            $stat['size'] = $GLOBALS['reportedSize'];
        }
        return $stat;
    }
}

namespace {
    use Componenta\Stdlib\Exception\FileReadException;
    use Componenta\Stdlib\Exception\FileSizeLimitException;
    use Componenta\Stdlib\FileReader;
    use Componenta\Stdlib\FileReadLock;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $path = $_SERVER['argv'][1];
    $bytes = "ab\0cdef";
    file_put_contents($path, $bytes);

    foreach ([-1, 0, 2] as $reported) {
        $GLOBALS['reportedSize'] = $reported;
        if (FileReader::read($path) !== $bytes
            || FileReader::readPrefix($path, 3) !== substr($bytes, 0, 3)
            || FileReader::readRange($path, 4, 3) !== substr($bytes, 4, 3)
            || FileReader::readRange($path, 100, 2) !== ''
            || FileReader::readTail($path, 0) !== ''
            || implode('', iterator_to_array(FileReader::readChunks($path, 2))) !== $bytes) {
            throw new LogicException('Streaming or representable range incorrectly depended on the reported size.');
        }
        try {
            FileReader::read($path, 3);
            throw new LogicException('A wrapped reported size bypassed the complete read limit.');
        } catch (FileSizeLimitException) {
        }
        try {
            FileReader::readTail($path, 2, FileReadLock::Shared);
            throw new LogicException('A truncated size was accepted as an actual file end.');
        } catch (FileReadException) {
        }
        $handle = fopen($path, 'r+b');
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new LogicException('Failed tail read leaked its lock.');
            }
        } finally {
            fclose($handle);
        }
    }

    // With unreliable size metadata, lazy consumers may see complete items
    // before a later actual-byte limit failure. Never deliver excess bytes.
    $GLOBALS['reportedSize'] = 2;
    $delivered = [];
    try {
        foreach (FileReader::readChunks($path, 2, maxBytes: 3) as $chunk) {
            $delivered[] = $chunk;
        }
        throw new LogicException('Lazy chunks bypassed the actual-byte limit.');
    } catch (FileSizeLimitException) {
        if ($delivered !== ['ab']) {
            throw new LogicException('Unexpected chunks at an unreliable size boundary.');
        }
    }

    file_put_contents($path, "a\nb\nc\n");
    $delivered = [];
    try {
        foreach (FileReader::readLines($path, maxBytes: 4) as $line) {
            $delivered[] = $line;
        }
        throw new LogicException('Lazy lines bypassed the actual-byte limit.');
    } catch (FileSizeLimitException) {
        if ($delivered !== ["a\n", "b\n"]) {
            throw new LogicException('Unexpected lines at an unreliable size boundary.');
        }
    }

    file_put_contents($path, $bytes);
    $GLOBALS['reportedSize'] = strlen($bytes);
    if (FileReader::readTail($path, 3) !== substr($bytes, -3)
        || FileReader::readTail($path, 10) !== $bytes
        || FileReader::readTail($path, 1) !== 'f') {
        throw new LogicException('Verification changed the actual tail bytes.');
    }

    file_put_contents($path, '');
    $GLOBALS['reportedSize'] = 0;
    if (FileReader::readTail($path, 1) !== '') {
        throw new LogicException('An empty file did not produce an empty tail.');
    }

    echo "Narrow file size contract verified.\n";
}
