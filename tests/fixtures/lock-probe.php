<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function flock($handle, int $operation, ?int &$wouldBlock = null): bool
    {
        // Handshake with the test process while its exclusive lock is held.
        fwrite(STDOUT, "LOCK\n");
        fflush(STDOUT);
        return \flock($handle, $operation, $wouldBlock);
    }
}

namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    use Componenta\Stdlib\Exception\FileLockException;
    use Componenta\Stdlib\Exception\FileSizeLimitException;
    use Componenta\Stdlib\FileReader;
    use Componenta\Stdlib\FileReadLock;

    $path = $_SERVER['argv'][1];
    $method = $_SERVER['argv'][2];
    $lock = match ($_SERVER['argv'][3]) {
        'Shared' => FileReadLock::Shared,
        'SharedNonBlocking' => FileReadLock::SharedNonBlocking,
        default => throw new LogicException('Unexpected probe mode.'),
    };
    $delivered = '';
    try {
        $value = match ($method) {
            'read' => FileReader::read($path, 4, $lock),
            'readPrefix' => FileReader::readPrefix($path, 2, $lock),
            'readRange' => FileReader::readRange($path, 2, 2, $lock),
            'readTail' => FileReader::readTail($path, 2, $lock),
            'readChunks' => FileReader::readChunks($path, 2, 4, $lock),
            'readLines' => FileReader::readLines($path, 4, 2, $lock),
        };
        if (is_string($value)) {
            $delivered = $value;
        } else {
            foreach ($value as $part) {
                $delivered .= $part;
            }
        }
        echo 'RESULT ' . base64_encode($delivered), "\n";
    } catch (FileLockException $error) {
        if (!$error->wouldBlock) {
            throw $error;
        }
        echo "BUSY\n";
    } catch (FileSizeLimitException $error) {
        echo 'LIMIT ', $error->maxBytes, ' ', strlen($delivered), "\n";
    }
}
