<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\Exception\FileExceptionInterface;
use Componenta\Stdlib\Exception\FileLineSizeLimitException;
use Componenta\Stdlib\Exception\FileLockException;
use Componenta\Stdlib\Exception\FileSizeLimitException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use PHPUnit\Framework\Assert;

function lockFixture(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'file-lock-');
    Assert::assertIsString($path);
    Assert::assertSame(strlen($content), file_put_contents($path, $content));
    return $path;
}

function readWithLock(string $path, string $method, FileReadLock $lock): string
{
    return match ($method) {
        'read' => FileReader::read($path, maxBytes: 4, lock: $lock),
        'readPrefix' => FileReader::readPrefix($path, 2, lock: $lock),
        'readRange' => FileReader::readRange($path, 2, 2, lock: $lock),
        'readTail' => FileReader::readTail($path, 2, lock: $lock),
        'readChunks' => implode('', iterator_to_array(FileReader::readChunks($path, 2, 4, $lock))),
        'readLines' => implode('', iterator_to_array(FileReader::readLines($path, 4, 2, $lock))),
    };
}

/** @param resource $pipe */
function lockProbeLine($pipe): ?string
{
    $read = [$pipe];
    $write = $except = null;
    Assert::assertSame(1, stream_select($read, $write, $except, 5), 'Timed out waiting for child process.');
    $line = fgets($pipe);
    return $line === false ? null : rtrim($line, "\r\n");
}

/**
 * A subprocess must signal entry into flock and finish within the timeout.
 * The cleanup path terminates a child if a regression would leave it blocked.
 *
 * @param \Closure(resource): void $check
 */
function lockProbe(string $path, string $method, FileReadLock $lock, \Closure $check): void
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/fixtures/lock-probe.php', $path, $method, $lock->name],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    Assert::assertIsResource($process);
    fclose($pipes[0]);
    $completed = false;
    try {
        $check($pipes[1]);
        Assert::assertNull(lockProbeLine($pipes[1]), 'Unexpected output after probe result.');
        $completed = true;
    } finally {
        if (!$completed) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status = proc_close($process);
    }
    Assert::assertSame(0, $status, (string) $errors);
}

dataset('locked read methods', ['read', 'readPrefix', 'readRange', 'readTail', 'readChunks', 'readLines']);

test('all read operations accept both shared lock modes and preserve their results', function (string $method): void {
    $path = lockFixture("a\nb\n");
    try {
        $expected = match ($method) {
            'readPrefix' => "a\n",
            'readRange', 'readTail' => "b\n",
            default => "a\nb\n",
        };
        foreach (FileReadLock::cases() as $lock) {
            Assert::assertSame($expected, readWithLock($path, $method, $lock));
            $writer = fopen($path, 'r+b');
            Assert::assertIsResource($writer);
            try {
                Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB), 'Completed read must release the lock.');
            } finally {
                fclose($writer);
            }
        }
        Assert::assertSame("a\nb\n", file_get_contents($path));
    } finally {
        unlink($path);
    }
})->with('locked read methods');

test('nonblocking mode reports real writer contention for every operation', function (string $method): void {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
        $this->markTestSkipped('POSIX subprocess locking required.');
    }
    $path = lockFixture("a\nb\n");
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    try {
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
        lockProbe($path, $method, FileReadLock::SharedNonBlocking, static function ($pipe): void {
            Assert::assertSame('LOCK', lockProbeLine($pipe));
            Assert::assertSame('BUSY', lockProbeLine($pipe));
        });

        // Advisory locks do not change default, explicitly unlocked reading.
        $expected = match ($method) {
            'readPrefix' => "a\n",
            'readRange', 'readTail' => "b\n",
            default => "a\nb\n",
        };
        Assert::assertSame($expected, readWithLock($path, $method, FileReadLock::None));
    } finally {
        fclose($writer);
        unlink($path);
    }
})->with('locked read methods');

test('blocking mode waits for a writer and reads the size and content after acquisition', function (string $method): void {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
        $this->markTestSkipped('POSIX subprocess locking required.');
    }
    // Complete reads must not reject the old oversized file before locking.
    // Range and tail must not use the old, shorter size for positioning.
    $initial = in_array($method, ['readRange', 'readTail'], true) ? 'x' : 'old oversized content';
    $path = lockFixture($initial);
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    try {
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
        lockProbe($path, $method, FileReadLock::Shared, static function ($pipe) use ($writer, $method): void {
            Assert::assertSame('LOCK', lockProbeLine($pipe));
            $read = [$pipe];
            $write = $except = null;
            Assert::assertSame(0, stream_select($read, $write, $except, 0, 100000), 'Blocking read returned before the writer released its lock.');
            Assert::assertTrue(ftruncate($writer, 0));
            Assert::assertTrue(rewind($writer));
            Assert::assertSame(4, fwrite($writer, "a\nb\n"));
            Assert::assertTrue(fflush($writer));
            Assert::assertTrue(flock($writer, LOCK_UN));
            $expected = match ($method) {
                'readPrefix' => "a\n",
                'readRange', 'readTail' => "b\n",
                default => "a\nb\n",
            };
            Assert::assertSame('RESULT ' . base64_encode($expected), lockProbeLine($pipe));
        });
    } finally {
        fclose($writer);
        unlink($path);
    }
})->with('locked read methods');

test('blocking complete reads enforce the new size before delivering any data', function (string $method): void {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
        $this->markTestSkipped('POSIX subprocess locking required.');
    }
    $path = lockFixture("a\n");
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    try {
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
        lockProbe($path, $method, FileReadLock::Shared, static function ($pipe) use ($writer): void {
            Assert::assertSame('LOCK', lockProbeLine($pipe));
            Assert::assertSame(0, fseek($writer, 0, SEEK_END));
            Assert::assertSame(4, fwrite($writer, "b\nc\n"));
            Assert::assertTrue(fflush($writer));
            Assert::assertTrue(flock($writer, LOCK_UN));
            Assert::assertSame('LIMIT 4 0', lockProbeLine($pipe));
        });
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
    } finally {
        fclose($writer);
        unlink($path);
    }
})->with(['read', 'readChunks', 'readLines']);

test('generators acquire lazily, hold shared locks concurrently and release on exhaustion or destruction', function (FileReadLock $lock): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Independent same-process flock handles require POSIX semantics.');
    }
    $path = lockFixture("a\nb\n");
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    try {
        $chunks = FileReader::readChunks($path, 2, lock: $lock);
        $lines = FileReader::readLines($path, lock: $lock);
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB), 'Unstarted generators must not lock the file.');
        Assert::assertTrue(flock($writer, LOCK_UN));

        Assert::assertSame("a\n", $chunks->current());
        Assert::assertSame("a\n", $lines->current());
        Assert::assertFalse(flock($writer, LOCK_EX | LOCK_NB));
        foreach ($chunks as $chunk) {
            Assert::assertSame("a\n", $chunk);
            break;
        }
        Assert::assertFalse(flock($writer, LOCK_EX | LOCK_NB), 'A retained suspended generator still holds its lock.');
        unset($chunks);
        Assert::assertFalse(flock($writer, LOCK_EX | LOCK_NB), 'The second reader still holds a shared lock.');
        $lines->next();
        Assert::assertSame("b\n", $lines->current());
        $lines->next();
        Assert::assertFalse($lines->valid());
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB), 'Exhaustion must release the final lock.');
    } finally {
        unset($chunks, $lines);
        fclose($writer);
        unlink($path);
    }
})->with([FileReadLock::Shared, FileReadLock::SharedNonBlocking]);

test('generator cancellation and line or file limits release the acquired lock', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Independent same-process flock handles require POSIX semantics.');
    }
    $path = lockFixture("a\nb\n");
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    try {
        $iterator = FileReader::readChunks($path, 2, lock: FileReadLock::SharedNonBlocking);
        Assert::assertSame("a\n", $iterator->current());
        $cause = new \LogicException('Cancelled by caller.');
        try {
            $iterator->throw($cause);
            Assert::fail('Expected caller exception.');
        } catch (\LogicException $error) {
            Assert::assertSame($cause, $error);
        }
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
        Assert::assertTrue(flock($writer, LOCK_UN));

        foreach ([
            FileReader::readChunks($path, maxBytes: 1, lock: FileReadLock::SharedNonBlocking),
            FileReader::readLines($path, maxLineBytes: 1, lock: FileReadLock::SharedNonBlocking),
        ] as $read) {
            try {
                iterator_to_array($read);
                Assert::fail('Expected a limit failure.');
            } catch (FileSizeLimitException|FileLineSizeLimitException $error) {
                Assert::assertInstanceOf(FileExceptionInterface::class, $error);
            }
            Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
            Assert::assertTrue(flock($writer, LOCK_UN));
        }
    } finally {
        unset($iterator);
        fclose($writer);
        unlink($path);
    }
});

test('native lock failures preserve causes and restore handlers and resources', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = lockFixture("a\nb\n");
    try {
        Assert::assertSame("Lock failures verified.\n", runReaderFixture('lock-failures', $path));
    } finally {
        unlink($path);
    }
});
