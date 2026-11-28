<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\FileExceptionInterface;
use Componenta\Stdlib\Exception\FileCloseException;
use Componenta\Stdlib\Exception\FileLineSizeLimitException;
use Componenta\Stdlib\Exception\FileLockException;
use Componenta\Stdlib\Exception\FileReadException;
use Componenta\Stdlib\Exception\FileSizeLimitException;
use Componenta\Stdlib\Exception\FileUnavailableException;
use Componenta\Stdlib\Exception\InvalidFileException;

final class FileReader
{
    private const int READ_CHUNK_BYTES = 65536;
    private const int READ_AHEAD_THRESHOLD = 8192;

    private function __construct()
    {
    }

    /**
     * Read the entire file, or fail if it exceeds an explicitly supplied limit.
     * Null means no caller-imposed byte limit.
     *
     * @throws FileExceptionInterface
     * @throws \InvalidArgumentException If the limit is negative.
     */
    public static function read(
        string $path,
        ?int $maxBytes = null,
        FileReadLock $lock = FileReadLock::None,
    ): string {
        return self::collect(self::readChunks($path, maxBytes: $maxBytes, lock: $lock));
    }

    /**
     * Read at most the requested number of bytes from the beginning.
     *
     * @throws FileExceptionInterface
     * @throws \InvalidArgumentException If the limit is negative.
     */
    public static function readPrefix(
        string $path,
        int $maxBytes,
        FileReadLock $lock = FileReadLock::None,
    ): string {
        return self::readRange($path, 0, $maxBytes, $lock);
    }

    /**
     * Read up to length bytes from a zero-based offset; a positive offset at
     * or beyond the opened file's reported size returns an empty string.
     *
     * @throws FileExceptionInterface
     * @throws \InvalidArgumentException If the offset or length is negative.
     */
    public static function readRange(
        string $path,
        int $offset,
        int $length,
        FileReadLock $lock = FileReadLock::None,
    ): string {
        self::requireNonnegative($offset);
        self::requireNonnegative($length);

        return self::collect(self::withFile(
            $path,
            $lock,
            static function ($handle, int $size) use ($offset, $length): \Generator {
                if ($length === 0 || ($offset > 0 && $offset >= $size)) {
                    return;
                }
                if ($offset > 0) {
                    self::seek($handle, $offset);
                }
                yield from self::blocks($handle, $length, self::READ_CHUNK_BYTES, complete: false);
            },
        ));
    }

    /**
     * Read at most length bytes ending at the opened file's reported size.
     * Concurrent changes are not an atomic snapshot.
     *
     * @throws FileExceptionInterface
     * @throws \InvalidArgumentException If the length is negative.
     */
    public static function readTail(
        string $path,
        int $length,
        FileReadLock $lock = FileReadLock::None,
    ): string {
        self::requireNonnegative($length);

        return self::collect(self::withFile(
            $path,
            $lock,
            static function ($handle, int $size) use ($length): \Generator {
                $length = min($size, $length);
                if ($length === 0) {
                    return;
                }
                if ($size > $length) {
                    self::seek($handle, $size - $length);
                }
                yield from self::blocks($handle, $length, self::READ_CHUNK_BYTES, complete: false);
            },
        ));
    }

    /**
     * Lazily read the complete file in nonempty chunks. All except the last
     * have exactly chunkSize bytes. A total byte limit is enforced throughout.
     * The one-shot generator owns its handle and any lock until exhaustion or destruction.
     *
     * @return \Generator<int, string, mixed, void>
     * @throws \InvalidArgumentException If the chunk size is not positive or the limit is negative.
     * @throws FileExceptionInterface During iteration.
     */
    public static function readChunks(
        string $path,
        int $chunkSize = self::READ_CHUNK_BYTES,
        ?int $maxBytes = null,
        FileReadLock $lock = FileReadLock::None,
    ): \Generator {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be positive.');
        }
        self::requireNonnegative($maxBytes);

        return self::withFile(
            $path,
            $lock,
            static function ($handle, int $size) use ($chunkSize, $maxBytes): \Generator {
                self::checkSize($size, $maxBytes);
                return self::blocks($handle, $maxBytes, $chunkSize, complete: true);
            },
        );
    }

    /**
     * Lazily read the complete file as LF-delimited binary lines. LF and CRLF
     * terminators are retained. A final unterminated line is returned as-is.
     * Line limits include terminators; null means no caller-imposed limit.
     *
     * @return \Generator<int, string, mixed, void>
     * @throws \InvalidArgumentException If either limit is negative.
     * @throws FileExceptionInterface During iteration.
     */
    public static function readLines(
        string $path,
        ?int $maxBytes = null,
        ?int $maxLineBytes = null,
        FileReadLock $lock = FileReadLock::None,
    ): \Generator {
        self::requireNonnegative($maxBytes);
        self::requireNonnegative($maxLineBytes);

        return self::withFile(
            $path,
            $lock,
            static function ($handle, int $size) use ($maxBytes, $maxLineBytes): \Generator {
                self::checkSize($size, $maxBytes);
                return self::lines($handle, $maxBytes, $maxLineBytes);
            },
        );
    }

    /**
     * @param resource $handle
     * @return \Generator<int, string, mixed, void>
     * @throws FileExceptionInterface
     */
    private static function lines($handle, ?int $maxBytes, ?int $maxLineBytes): \Generator
    {
        $line = '';
        foreach (self::blocks($handle, $maxBytes, self::READ_CHUNK_BYTES, complete: true) as $block) {
            $offset = 0;
            $blockLength = strlen($block);
            while ($offset < $blockLength) {
                $newline = strpos($block, "\n", $offset);
                $end = $newline === false ? $blockLength : $newline + 1;
                $length = $end - $offset;
                if ($maxLineBytes !== null && strlen($line) > $maxLineBytes - $length) {
                    throw new FileLineSizeLimitException($maxLineBytes);
                }
                $line .= substr($block, $offset, $length);
                $offset = $end;
                if ($newline !== false) {
                    yield $line;
                    $line = '';
                }
            }
        }
        if ($line !== '') {
            yield $line;
        }
    }

    /** @throws \InvalidArgumentException */
    private static function requireNonnegative(?int $value): void
    {
        if ($value !== null && $value < 0) {
            throw new \InvalidArgumentException('Byte counts and offsets must be nonnegative.');
        }
    }

    /** @throws FileSizeLimitException */
    private static function checkSize(int $size, ?int $maxBytes): void
    {
        if ($maxBytes !== null && $size > $maxBytes) {
            throw new FileSizeLimitException($maxBytes);
        }
    }

    /** @param iterable<int, string> $chunks */
    private static function collect(iterable $chunks): string
    {
        $content = '';
        foreach ($chunks as $chunk) {
            $content .= $chunk;
        }
        return $content;
    }

    /**
     * The handler is installed only around native calls, never around a yield.
     *
     * @param \Closure(resource, int): \Generator<int, string, mixed, void> $consume
     * @return \Generator<int, string, mixed, void>
     * @throws FileExceptionInterface
     */
    private static function withFile(string $path, FileReadLock $lock, \Closure $consume): \Generator
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')
            || strncasecmp($path, 'data:', 5) === 0) {
            throw new InvalidFileException('Expected a local file path.');
        }

        $handle = null;
        $failure = null;
        try {
            set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
            try {
                [$resolved, $device, $inode] = self::resolve($path);
                // Nonblocking open on POSIX avoids blocking on a substituted FIFO.
                $handle = fopen($resolved, PHP_OS_FAMILY === 'Windows' ? 'rb' : 'rbn');
                if ($handle === false) {
                    throw new FileReadException('Unable to open file.');
                }

                $size = self::inspect($handle, $device, $inode);
                if ($lock !== FileReadLock::None) {
                    self::acquireLock($handle, $lock);
                    // A cooperating writer may have changed the file while we
                    // waited. Reinspect the locked handle, never the path.
                    $size = self::inspect($handle, $device, $inode);
                }
            } catch (\ErrorException|\ValueError $error) {
                throw new FileReadException('Unable to open or inspect file.', previous: $error);
            } finally {
                restore_error_handler();
            }

            yield from $consume($handle, $size);
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            if (is_resource($handle)) {
                self::close($handle, $failure);
            }
        }
    }

    /**
     * Called inside the native warning scope of withFile().
     *
     * @param resource $handle
     * @return non-negative-int
     * @throws FileExceptionInterface
     */
    private static function inspect($handle, int $device, int $inode): int
    {
        $stat = fstat($handle);
        if ($stat === false) {
            throw new FileReadException('Unable to inspect opened file.');
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new InvalidFileException('Source is not a regular file.');
        }
        if ($stat['dev'] !== $device || $stat['ino'] !== $inode) {
            throw new FileReadException('File changed during opening.');
        }

        return max(0, $stat['size']);
    }

    /**
     * Called inside the native warning scope of withFile().
     * Closing the owned descriptor releases its lock.
     *
     * @param resource $handle
     * @throws FileLockException
     */
    private static function acquireLock($handle, FileReadLock $lock): void
    {
        $operation = match ($lock) {
            FileReadLock::None => 0,
            FileReadLock::Shared => LOCK_SH,
            FileReadLock::SharedNonBlocking => LOCK_SH | LOCK_NB,
        };
        if ($operation === 0) {
            return;
        }
        // Locking is optional. A disabled native function must not break
        // unlocked reads or leak an undefined-function Error to the caller.
        if (!function_exists('flock')) {
            throw new FileLockException();
        }
        $wouldBlock = 0;
        try {
            $acquired = flock($handle, $operation, $wouldBlock);
        } catch (\ErrorException|\ValueError $error) {
            throw new FileLockException(previous: $error);
        }
        if (!$acquired) {
            throw new FileLockException(
                wouldBlock: $lock === FileReadLock::SharedNonBlocking && $wouldBlock === 1,
            );
        }
    }

    /**
     * @param resource $handle
     * @return \Generator<int, string, mixed, void>
     * @throws FileReadException
     * @throws FileSizeLimitException
     */
    private static function blocks($handle, ?int $maxBytes, int $chunkSize, bool $complete): \Generator
    {
        $remaining = $maxBytes;
        $chunk = '';
        $readAhead = $chunkSize <= self::READ_AHEAD_THRESHOLD;

        while ($complete || $remaining === null || $remaining > 0) {
            $wanted = $readAhead
                ? self::READ_CHUNK_BYTES
                : min(self::READ_CHUNK_BYTES, $chunkSize - strlen($chunk));
            // Probe only one byte at a complete-read limit, without integer overflow.
            $length = $remaining === null ? $wanted : ($remaining <= 0 ? 1 : min($wanted, $remaining));
            $bytes = self::readNative($handle, max(1, $length));
            if ($bytes === null) {
                break;
            }
            $count = strlen($bytes);
            if ($maxBytes !== null) {
                if ($count > $remaining) {
                    throw new FileSizeLimitException($maxBytes);
                }
                $remaining -= $count;
            }

            // The ordinary large-chunk path does not copy or split native blocks.
            $needed = $chunkSize - strlen($chunk);
            if ($count <= $needed) {
                $chunk .= $bytes;
                if ($count === $needed) {
                    yield $chunk;
                    $chunk = '';
                }
                continue;
            }

            // Small logical chunks share a bounded native read buffer. Carry a
            // partial chunk across short reads; never yield an empty chunk.
            $offset = 0;
            if ($chunk !== '') {
                $chunk .= substr($bytes, 0, $needed);
                $offset = $needed;
                yield $chunk;
                $chunk = '';
            }
            while ($count - $offset >= $chunkSize) {
                yield substr($bytes, $offset, $chunkSize);
                $offset += $chunkSize;
            }
            if ($offset < $count) {
                $chunk = substr($bytes, $offset);
            }
        }
        if ($chunk !== '') {
            yield $chunk;
        }
    }

    /**
     * @param resource $handle
     * @param positive-int $length
     * @throws FileReadException
     */
    private static function readNative($handle, int $length): ?string
    {
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            if (feof($handle)) {
                return null;
            }
            $chunk = fread($handle, $length);
            if ($chunk === false || strlen($chunk) > $length) {
                throw new FileReadException('Unable to read file content.');
            }
            if ($chunk === '') {
                if (!feof($handle)) {
                    throw new FileReadException('File made no progress before EOF.');
                }
                return null;
            }
            return $chunk;
        } catch (\ErrorException|\ValueError $error) {
            throw new FileReadException('Unable to read file content.', previous: $error);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $handle
     * @throws FileReadException
     */
    private static function seek($handle, int $offset): void
    {
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            if (fseek($handle, $offset, SEEK_SET) !== 0) {
                throw new FileReadException('Unable to seek file.');
            }
        } catch (\ErrorException|\ValueError $error) {
            throw new FileReadException('Unable to seek file.', previous: $error);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $handle
     * @throws FileCloseException
     */
    private static function close($handle, ?\Throwable $failure): void
    {
        set_error_handler(self::nativeWarning(...), E_WARNING | E_NOTICE);
        try {
            $closed = fclose($handle);
        } catch (\Throwable $error) {
            if ($failure !== null || $error instanceof \ErrorException || $error instanceof \ValueError) {
                throw new FileCloseException('Unable to close file.', previous: $error, readFailure: $failure);
            }
            throw $error;
        } finally {
            restore_error_handler();
        }
        if (!$closed) {
            throw new FileCloseException('Unable to close file.', readFailure: $failure);
        }
    }

    private static function nativeWarning(int $severity, string $message): never
    {
        throw new \ErrorException($message, 0, $severity);
    }

    /**
     * @return array{string, int, int} Resolved path, device and inode.
     * @throws FileExceptionInterface
     */
    private static function resolve(string $path): array
    {
        // stat() checks the requested path rather than a cached canonical path.
        clearstatcache(true, $path);
        try {
            $stat = stat($path);
            if ($stat === false) {
                throw new FileUnavailableException('File does not exist or cannot be accessed.');
            }
        } catch (\ErrorException|\ValueError $error) {
            throw new FileUnavailableException('File does not exist or cannot be accessed.', previous: $error);
        }

        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new InvalidFileException('Source is not a regular file.');
        }

        $device = $stat['dev'];
        $inode = $stat['ino'];
        if ($inode === 0) {
            // Some filesystems do not provide useful inode identifiers.
            clearstatcache(true);
        }

        try {
            $resolved = self::resolveMatchingPath($path, $device, $inode);
        } catch (FileUnavailableException) {
            // An ancestor symlink can remain cached after clearing the exact path.
            clearstatcache(true);
            $resolved = self::resolveMatchingPath($path, $device, $inode);
        }

        return [$resolved, $device, $inode];
    }

    /** @throws FileUnavailableException */
    private static function resolveMatchingPath(string $path, int $device, int $inode): string
    {
        try {
            $resolved = realpath($path);
            if ($resolved === false) {
                throw new FileUnavailableException('File does not exist or cannot be accessed.');
            }
            if ($resolved !== $path) {
                $stat = stat($resolved);
                if ($stat === false || ($stat['mode'] & 0170000) !== 0100000
                    || $stat['dev'] !== $device || $stat['ino'] !== $inode) {
                    throw new FileUnavailableException('File changed during path resolution.');
                }
            }
        } catch (\ErrorException|\ValueError $error) {
            throw new FileUnavailableException('File does not exist or cannot be accessed.', previous: $error);
        }

        return $resolved;
    }
}
