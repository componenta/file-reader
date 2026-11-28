<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\Exception\FileExceptionInterface;
use Componenta\Stdlib\Exception\FileLineSizeLimitException;
use Componenta\Stdlib\Exception\FileReadException;
use Componenta\Stdlib\Exception\FileSizeLimitException;
use Componenta\Stdlib\Exception\FileUnavailableException;
use Componenta\Stdlib\Exception\InvalidFileException;
use Componenta\Stdlib\FileReader;
use PHPUnit\Framework\Assert;

function readerFixture(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'file-reader-');
    Assert::assertIsString($path);
    Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
    return $path;
}

function runReaderFixture(string $name, string ...$arguments): string
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/fixtures/' . $name . '.php', ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    Assert::assertIsResource($process);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    Assert::assertSame(0, proc_close($process), (string) $output . (string) $errors);
    Assert::assertIsString($output);
    return $output;
}

test('complete reads preserve exact binary content across chunk boundaries', function (int $size): void {
    $bytes = substr(str_repeat("x\0\xff", intdiv($size, 3) + 1), 0, $size);
    $path = readerFixture($bytes);
    try {
        Assert::assertSame($bytes, FileReader::read($path, $size));
        Assert::assertSame($bytes, FileReader::read($path, PHP_INT_MAX));
        Assert::assertSame($bytes, file_get_contents($path));
        Assert::assertSame(substr($bytes, 0, 5), FileReader::readPrefix($path, 5));
        Assert::assertSame('', FileReader::readPrefix($path, 0));
        if ($size > 0) {
            try {
                FileReader::read($path, $size - 1);
                Assert::fail('Expected the complete-read limit to fail.');
            } catch (FileSizeLimitException $error) {
                Assert::assertSame($size - 1, $error->maxBytes);
                Assert::assertInstanceOf(FileExceptionInterface::class, $error);
            }
        }
    } finally {
        unlink($path);
    }
})->with([0, 1, 65535, 65536, 65537, 131072, 131073]);

test('negative limits are rejected before accessing the path', function (string $method): void {
    $this->expectException(\InvalidArgumentException::class);
    FileReader::$method('', -1);
})->with(['read', 'readPrefix']);

test('invalid paths and nonregular files are rejected by both operations', function (string $method): void {
    foreach (['', "bad\0path", 'php://memory', 'data:text/plain,x', 'https://example.invalid/a', __DIR__] as $path) {
        try {
            FileReader::$method($path, 10);
            Assert::fail('Expected invalid file.');
        } catch (FileExceptionInterface $error) {
            Assert::assertInstanceOf(InvalidFileException::class, $error);
        }
    }
})->with(['read', 'readPrefix']);

test('a missing path is unavailable and the caller error handler is restored', function (string $method): void {
    $handler = static function (): never { throw new \LogicException('Unexpected leaked warning.'); };
    set_error_handler($handler);
    try {
        try {
            FileReader::$method(__DIR__ . '/does-not-exist', 10);
            Assert::fail('Expected unavailable file.');
        } catch (FileUnavailableException) {
            Assert::assertTrue(true);
        }
        $previous = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        Assert::assertSame($handler, $previous);
    } finally {
        restore_error_handler();
    }
})->with(['read', 'readPrefix']);

test('a symlink to a regular file is accepted and a broken symlink is unavailable', function (): void {
    if (!function_exists('symlink') || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Symlink support required.');
    }
    $path = readerFixture('source');
    $link = $path . '.link';
    try {
        Assert::assertTrue(symlink($path, $link));
        Assert::assertSame('source', FileReader::read($link, 6));
        Assert::assertSame('sou', FileReader::readPrefix($link, 3));
        unlink($path);
        $this->expectException(FileUnavailableException::class);
        FileReader::read($link, 6);
    } finally {
        if (is_link($link)) {
            unlink($link);
        }
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('special files and a substituted FIFO are rejected without blocking', function (string $method): void {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_mkfifo') || !function_exists('pcntl_alarm') || !function_exists('proc_open')) {
        $this->markTestSkipped('POSIX FIFO and subprocess support required.');
    }
    $path = readerFixture('source');
    $fifo = $path . '.fifo';
    try {
        Assert::assertTrue(posix_mkfifo($fifo, 0600));
        try {
            FileReader::$method($fifo, 8192);
            Assert::fail('Expected special-file rejection.');
        } catch (InvalidFileException) {
            Assert::assertTrue(true);
        }
        Assert::assertSame("Rejected substituted FIFO.\n", runReaderFixture('replace-with-fifo', $path, $fifo, $method));
    } finally {
        foreach ([$path, $fifo] as $entry) {
            if (file_exists($entry)) {
                unlink($entry);
            }
        }
    }
})->with(['read', 'readPrefix']);

test('an unreadable regular file is classified as an acquisition failure', function (): void {
    $path = readerFixture('source');
    try {
        chmod($path, 0000);
        clearstatcache(true, $path);
        if (is_readable($path)) {
            $this->markTestSkipped('Current privileges permit reading the file.');
        }
        try {
            FileReader::read($path, 100);
            Assert::fail('Expected a file acquisition failure.');
        } catch (FileExceptionInterface $error) {
            Assert::assertTrue($error instanceof FileReadException || $error instanceof FileUnavailableException);
        }
    } finally {
        chmod($path, 0600);
        unlink($path);
    }
});

test('growth after the opened-file size check is bounded', function (string $method): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = readerFixture('abcd');
    try {
        Assert::assertSame("Growth handled.\n", runReaderFixture('file-growth', $path, $method));
    } finally {
        unlink($path);
    }
})->with(['read', 'readPrefix']);

test('stalled reads and double failures retain their cause and restore the caller handler', function (string $method): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = readerFixture('plain text');
    try {
        Assert::assertSame("Both failures preserved; handler restored.\n", runReaderFixture('file-cleanup-failure', $path, 'unused', $method));
        Assert::assertSame("Stalled read rejected.\n", runReaderFixture('stalled-read', $path, $method));
    } finally {
        unlink($path);
    }
})->with(['read', 'readPrefix']);

test('complete reads without a limit preserve binary contents and empty files', function (string $bytes): void {
    $path = readerFixture($bytes);
    try {
        Assert::assertSame($bytes, FileReader::read($path));
        Assert::assertSame($bytes, FileReader::read($path, maxBytes: null));
    } finally {
        unlink($path);
    }
})->with([[''], ["a\0\xff"], [str_repeat('a', 131073)]]);

test('range reads handle offsets, lengths and EOF without integer overflow', function (int $offset, int $length): void {
    $bytes = str_repeat("ab\0\xff", 32770) . 'end';
    $path = readerFixture($bytes);
    try {
        $expected = $offset >= strlen($bytes) ? '' : substr($bytes, $offset, $length);
        Assert::assertSame($expected, FileReader::readRange($path, $offset, $length));
        Assert::assertSame($bytes, file_get_contents($path));
    } finally {
        unlink($path);
    }
})->with([
    [0, 0], [0, 1], [3, 5], [65535, 65537], [131082, 10],
    [131083, 1], [PHP_INT_MAX, 1], [1, PHP_INT_MAX], [0, PHP_INT_MAX],
]);

test('range and tail reads of an empty file return an empty string', function (): void {
    $path = readerFixture('');
    try {
        Assert::assertSame('', FileReader::readRange($path, 0, 100));
        Assert::assertSame('', FileReader::readRange($path, PHP_INT_MAX, 100));
        Assert::assertSame('', FileReader::readTail($path, PHP_INT_MAX));
    } finally {
        unlink($path);
    }
});

test('tail reads retain the last available bytes in their original order', function (int $length): void {
    $bytes = str_repeat("ab\0\xff", 32770) . 'end';
    $path = readerFixture($bytes);
    try {
        $expected = $length === 0 ? '' : substr($bytes, -min($length, strlen($bytes)));
        Assert::assertSame($expected, FileReader::readTail($path, $length));
        Assert::assertSame($bytes, file_get_contents($path));
    } finally {
        unlink($path);
    }
})->with([0, 1, 3, 65536, 65537, 131083, PHP_INT_MAX]);

test('lazy chunks have stable consecutive keys and exact sizes except the last', function (int $chunkSize): void {
    $bytes = str_repeat("xy\0\xff", 32770) . 'end';
    $path = readerFixture($bytes);
    try {
        $chunks = iterator_to_array(FileReader::readChunks($path, $chunkSize, strlen($bytes)));
        $expected = $chunkSize === PHP_INT_MAX ? [$bytes] : str_split($bytes, $chunkSize);
        Assert::assertSame($expected, $chunks);
        Assert::assertSame($bytes, implode('', $chunks));
    } finally {
        unlink($path);
    }
})->with([1, 3, 7, 1024, 8191, 8192, 8193, 65535, 65536, 65537, 131083, PHP_INT_MAX]);

test('empty files yield neither chunks nor lines even at zero limits', function (): void {
    $path = readerFixture('');
    try {
        Assert::assertSame([], iterator_to_array(FileReader::readChunks($path, maxBytes: 0)));
        Assert::assertSame([], iterator_to_array(FileReader::readLines($path, maxBytes: 0, maxLineBytes: 0)));
    } finally {
        unlink($path);
    }
});

test('chunks and lines open lazily and resolve the file at first iteration', function (string $method): void {
    $path = readerFixture('old');
    unlink($path);
    try {
        $iterator = FileReader::$method($path);
        Assert::assertFalse(file_exists($path));
        Assert::assertSame(4, file_put_contents($path, "new\n"));
        Assert::assertSame(["new\n"], iterator_to_array($iterator));
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
})->with(['readChunks', 'readLines']);

test('an initial oversized file fails before delivering any chunk or line', function (string $method): void {
    $path = readerFixture("a\nb\n");
    try {
        $iterator = FileReader::$method($path, maxBytes: 3);
        try {
            $iterator->rewind();
            Assert::fail('Expected size limit before first yield.');
        } catch (FileSizeLimitException $error) {
            Assert::assertSame(3, $error->maxBytes);
        }
        Assert::assertFalse($iterator->valid());
    } finally {
        unlink($path);
    }
})->with(['readChunks', 'readLines']);

test('line reads preserve terminators, empty lines, binary data and final unterminated text', function (string $bytes, array $expected): void {
    $path = readerFixture($bytes);
    try {
        $lines = iterator_to_array(FileReader::readLines($path, maxBytes: strlen($bytes)));
        Assert::assertSame($expected, $lines);
        Assert::assertSame($bytes, implode('', $lines));
    } finally {
        unlink($path);
    }
})->with([
    ['one', ['one']],
    ["one\n", ["one\n"]],
    ["\n\n", ["\n", "\n"]],
    ["one\r\ntwo\n\rthree\0\xff", ["one\r\n", "two\n", "\rthree\0\xff"]],
    ["\r", ["\r"]],
    [str_repeat('a', 65535) . "\r\n" . str_repeat('b', 131072) . "\nend", [str_repeat('a', 65535) . "\r\n", str_repeat('b', 131072) . "\n", 'end']],
]);

test('line limits count bytes including the terminator and reject an oversized line', function (string $bytes, int $limit, bool $allowed): void {
    $path = readerFixture($bytes);
    try {
        $iterator = FileReader::readLines($path, maxLineBytes: $limit);
        if ($allowed) {
            Assert::assertSame($bytes, implode('', iterator_to_array($iterator)));
        } else {
            try {
                iterator_to_array($iterator);
                Assert::fail('Expected line-size limit.');
            } catch (FileLineSizeLimitException $error) {
                Assert::assertSame($limit, $error->maxLineBytes);
                Assert::assertInstanceOf(FileExceptionInterface::class, $error);
            }
        }
    } finally {
        unlink($path);
    }
})->with([
    ["a\r\n", 3, true], ["a\r\n", 2, false], ["\n", 0, false],
    ['a', 1, true], [str_repeat('x', 65537), 65536, false],
    [str_repeat('x', 65537), 65537, true], ['a', 0, false],
]);

test('invalid arguments are rejected immediately even for lazy methods', function (string $operation): void {
    $this->expectException(\InvalidArgumentException::class);
    match ($operation) {
        'read' => FileReader::read('', -1),
        'prefix' => FileReader::readPrefix('', -1),
        'range offset' => FileReader::readRange('', -1, 0),
        'range length' => FileReader::readRange('', 0, -1),
        'tail' => FileReader::readTail('', -1),
        'zero chunk' => FileReader::readChunks('', 0),
        'negative chunk' => FileReader::readChunks('', -1),
        'chunk limit' => FileReader::readChunks('', maxBytes: -1),
        'line total limit' => FileReader::readLines('', -1),
        'line limit' => FileReader::readLines('', maxLineBytes: -1),
    };
})->with(['read', 'prefix', 'range offset', 'range length', 'tail', 'zero chunk', 'negative chunk', 'chunk limit', 'line total limit', 'line limit']);

function readUsing(string $operation, string $path): mixed
{
    return match ($operation) {
        'range' => FileReader::readRange($path, 0, 3),
        'tail' => FileReader::readTail($path, 3),
        'chunks' => iterator_to_array(FileReader::readChunks($path, 3)),
        'lines' => iterator_to_array(FileReader::readLines($path)),
    };
}

test('all new operations reject missing paths, wrappers and directories', function (string $operation): void {
    foreach (['', "bad\0path", 'php://memory', 'data:text/plain,x', 'https://example.invalid/a', __DIR__] as $path) {
        try {
            readUsing($operation, $path);
            Assert::fail('Expected invalid file.');
        } catch (InvalidFileException) {
            Assert::assertTrue(true);
        }
    }
    $this->expectException(FileUnavailableException::class);
    readUsing($operation, __DIR__ . '/not-present');
})->with(['range', 'tail', 'chunks', 'lines']);

test('zero length range and tail still validate the file', function (string $operation): void {
    $this->expectException(FileUnavailableException::class);
    match ($operation) {
        'range' => FileReader::readRange(__DIR__ . '/missing', 100, 0),
        'tail' => FileReader::readTail(__DIR__ . '/missing', 0),
    };
})->with(['range', 'tail']);

test('iterator limits still reject growth after the opened file size check', function (string $method): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = readerFixture("a\nb\n");
    try {
        Assert::assertSame("Iterator growth rejected.\n", runReaderFixture('iterator-growth', $path, $method));
    } finally {
        unlink($path);
    }
})->with(['readChunks', 'readLines']);

test('seek failures, lazy handle lifetime and close failures are observable and handlers are restored', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = readerFixture("aa\nbb\ncc\n");
    try {
        Assert::assertSame("Lifetime and cleanup verified.\n", runReaderFixture('iterator-lifetime', $path));
    } finally {
        unlink($path);
    }
});

test('streaming reads do not buffer a file larger than the process memory limit', function (string $method): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = readerFixture('');
    try {
        $block = str_repeat(str_repeat('a', 1023) . "\n", 64);
        $file = fopen($path, 'wb');
        Assert::assertIsResource($file);
        try {
            for ($i = 0; $i < 384; $i++) {
                Assert::assertSame(65536, fwrite($file, $block));
            }
        } finally {
            fclose($file);
        }
        Assert::assertSame("Bounded memory verified.\n", runReaderFixture('streaming-memory', $path, $method));
    } finally {
        unlink($path);
    }
})->with(['readChunks', 'readLines']);

test('short native reads do not alter logical chunk boundaries or line contents', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $bytes = str_repeat("abc\0\xff\r\n", 17) . 'end';
    $path = readerFixture($bytes);
    try {
        Assert::assertSame("Short reads and EOF failure verified.\n", runReaderFixture('short-native-reads', $path));
    } finally {
        unlink($path);
    }
});

test('range and tail support offsets beyond two GiB without loading preceding bytes', function (): void {
    if (PHP_INT_SIZE < 8 || PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('64-bit POSIX sparse-file support required.');
    }
    $path = readerFixture('');
    $offset = 3 * 1024 * 1024 * 1024;
    try {
        $handle = fopen($path, 'wb');
        Assert::assertIsResource($handle);
        try {
            // A sparse fixture needs only one allocated data block.
            Assert::assertSame(0, fseek($handle, $offset));
            Assert::assertSame(8, fwrite($handle, 'lastdata'));
        } finally {
            fclose($handle);
        }
        clearstatcache(true, $path);
        Assert::assertSame($offset + 8, filesize($path));
        Assert::assertSame('lastdata', FileReader::readRange($path, $offset, 8));
        Assert::assertSame("\0\0lastdata", FileReader::readRange($path, $offset - 2, 10));
        Assert::assertSame('lastdata', FileReader::readTail($path, 8));
        Assert::assertSame('', FileReader::readRange($path, $offset + 8, 1));
        try {
            FileReader::read($path, 1024);
            Assert::fail('Expected the initial size limit.');
        } catch (FileSizeLimitException $error) {
            Assert::assertSame(1024, $error->maxBytes);
        }
    } finally {
        unlink($path);
    }
});

