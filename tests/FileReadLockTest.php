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
use Componenta\Stdlib\Tests\Support\ReaderFixture;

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
        Assert::assertSame("Lock failures verified.\n", ReaderFixture::run('lock-failures', $path));
    } finally {
        unlink($path);
    }
});

test('zero-byte operations honor requested locks and release them on completion', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Independent same-process flock handles require POSIX semantics.');
    }
    $path = lockFixture('');
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    $operations = [
        static fn (FileReadLock $lock): string => FileReader::read($path, 0, $lock),
        static fn (FileReadLock $lock): string => FileReader::readPrefix($path, 0, $lock),
        static fn (FileReadLock $lock): string => FileReader::readRange($path, 10, 0, $lock),
        static fn (FileReadLock $lock): string => FileReader::readTail($path, 0, $lock),
        static fn (FileReadLock $lock): string => implode('', iterator_to_array(FileReader::readChunks($path, maxBytes: 0, lock: $lock))),
        static fn (FileReadLock $lock): string => implode('', iterator_to_array(FileReader::readLines($path, maxBytes: 0, maxLineBytes: 0, lock: $lock))),
    ];
    try {
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
        foreach ($operations as $read) {
            Assert::assertSame('', $read(FileReadLock::None));
            try {
                $read(FileReadLock::SharedNonBlocking);
                Assert::fail('Expected contention even for a zero-byte read.');
            } catch (FileLockException $error) {
                Assert::assertTrue($error->wouldBlock);
            }
        }
        Assert::assertTrue(flock($writer, LOCK_UN));
        foreach ($operations as $read) {
            foreach ([FileReadLock::Shared, FileReadLock::SharedNonBlocking] as $lock) {
                Assert::assertSame('', $read($lock));
                Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
                Assert::assertTrue(flock($writer, LOCK_UN));
            }
        }
    } finally {
        fclose($writer);
        unlink($path);
    }
});

test('a waiting reader keeps the verified descriptor when the path is replaced', function (string $method): void {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
        $this->markTestSkipped('POSIX rename and subprocess locking required.');
    }
    $path = lockFixture("a\nb\n");
    $replacement = lockFixture("x\ny\n");
    $writer = fopen($path, 'r+b');
    Assert::assertIsResource($writer);
    try {
        Assert::assertTrue(flock($writer, LOCK_EX | LOCK_NB));
        lockProbe($path, $method, FileReadLock::Shared, static function ($pipe) use ($writer, $method, $path, $replacement): void {
            Assert::assertSame('LOCK', lockProbeLine($pipe));
            Assert::assertTrue(rename($replacement, $path));
            Assert::assertTrue(flock($writer, LOCK_UN));
            $expected = $method === 'readTail' ? "b\n" : "a\nb\n";
            Assert::assertSame('RESULT ' . base64_encode($expected), lockProbeLine($pipe));
        });
        Assert::assertSame("x\ny\n", FileReader::read($path, lock: FileReadLock::SharedNonBlocking));
    } finally {
        fclose($writer);
        if (file_exists($replacement)) {
            unlink($replacement);
        }
        unlink($path);
    }
})->with(['read', 'readTail']);

test('disabled flock is an expected optional lock failure while unlocked reads still work', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = lockFixture("a\nb\n");
    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=flock', __DIR__ . '/fixtures/disabled-flock.php', $path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        Assert::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::assertSame(0, proc_close($process), (string) $errors);
        Assert::assertSame("Disabled flock contract verified.\n", $output);
    } finally {
        unlink($path);
    }
});

