<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\Exception\FileExceptionInterface;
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
