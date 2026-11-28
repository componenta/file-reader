<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Componenta\Stdlib\Exception\FileExceptionInterface;
use Componenta\Stdlib\Exception\FileLockException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;

if (function_exists('flock')) {
    throw new LogicException('The fixture must run with native flock disabled.');
}
$path = $_SERVER['argv'][1];
$operations = [
    [static fn (FileReadLock $lock): string => FileReader::read($path, lock: $lock), "a\nb\n"],
    [static fn (FileReadLock $lock): string => FileReader::readPrefix($path, 2, $lock), "a\n"],
    [static fn (FileReadLock $lock): string => FileReader::readRange($path, 2, 2, $lock), "b\n"],
    [static fn (FileReadLock $lock): string => FileReader::readTail($path, 2, $lock), "b\n"],
    [static fn (FileReadLock $lock): string => implode('', iterator_to_array(FileReader::readChunks($path, 2, lock: $lock))), "a\nb\n"],
    [static fn (FileReadLock $lock): string => implode('', iterator_to_array(FileReader::readLines($path, lock: $lock))), "a\nb\n"],
];
$handler = static function (): never {
    throw new LogicException('A native warning leaked into the caller.');
};
set_error_handler($handler);
try {
    foreach ($operations as [$read, $expected]) {
        if ($read(FileReadLock::None) !== $expected) {
            throw new LogicException('Unlocked reading depends on flock.');
        }
        foreach ([FileReadLock::Shared, FileReadLock::SharedNonBlocking] as $lock) {
            try {
                $read($lock);
                throw new LogicException('Expected the unavailable lock to fail.');
            } catch (FileLockException $error) {
                if ($error->wouldBlock || !$error instanceof FileExceptionInterface) {
                    throw new LogicException('Unavailable flock is not contention.', previous: $error);
                }
            }
            $previous = set_error_handler(static fn (): bool => true);
            restore_error_handler();
            if ($previous !== $handler) {
                throw new LogicException('The caller error handler was not restored.');
            }
        }
    }
    echo "Disabled flock contract verified.\n";
} finally {
    restore_error_handler();
}
