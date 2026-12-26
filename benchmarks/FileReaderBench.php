<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Benchmarks;

use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use PhpBench\Attributes as Bench;
use RuntimeException;
use Throwable;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class FileReaderBench
{
    private string $small;
    private string $large;
    private string $lines;

    public function setUp(): void
    {
        $small = str_repeat('a', 1024);
        $large = str_repeat('a', 1048576);
        $line = str_repeat('a', 1023) . "\n";
        $fixtures = [];
        try {
            $fixtures[] = $this->small = $this->fixture($small);
            $fixtures[] = $this->large = $this->fixture($large);
            $fixtures[] = $this->lines = $this->fixture(str_repeat($line, 1024));

            self::verify('small read', FileReader::read($this->small, 1024), $small);
            self::verify('shared read', FileReader::read($this->small, 1024, FileReadLock::Shared), $small);
            self::verify('nonblocking shared read', FileReader::read($this->small, 1024, FileReadLock::SharedNonBlocking), $small);
            self::verify('large read', FileReader::read($this->large, 1048576), $large);
            self::verify('prefix', FileReader::readPrefix($this->large, 8192), substr($large, 0, 8192));
            self::verify('maximum limit', FileReader::read($this->small, PHP_INT_MAX), $small);
            self::verify('unlimited read', FileReader::read($this->large), $large);
            self::verify('range', FileReader::readRange($this->large, 500000, 8192), substr($large, 500000, 8192));
            self::verify('tail', FileReader::readTail($this->large, 8192), substr($large, -8192));
            self::verify('chunks', iterator_to_array(FileReader::readChunks($this->large), false), str_split($large, 65536));
            self::verify('small chunks', iterator_to_array(FileReader::readChunks($this->large, 1024), false), str_split($large, 1024));
            self::verify('byte chunks', iterator_to_array(FileReader::readChunks($this->small, 1), false), str_split($small));
            self::verify('odd chunks', iterator_to_array(FileReader::readChunks($this->large, 8191), false), str_split($large, 8191));
            self::verify('lines', iterator_to_array(FileReader::readLines($this->lines, maxLineBytes: 1024), false), array_fill(0, 1024, $line));
        } catch (Throwable $failure) {
            foreach ($fixtures as $path) {
                unlink($path);
            }
            throw $failure;
        }
    }

    private static function verify(string $subject, string|array $actual, string|array $expected): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException("Unexpected file bytes after $subject.");
        }
    }

    public function tearDown(): void
    {
        unlink($this->small);
        unlink($this->large);
        unlink($this->lines);
    }

    private function fixture(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'file-reader-bench-');
        if ($path === false) {
            throw new RuntimeException('Cannot create fixture.');
        }
        if (file_put_contents($path, $content) !== strlen($content)) {
            unlink($path);
            throw new RuntimeException('Cannot write fixture.');
        }
        return $path;
    }

    public function benchReadSmall(): void
    {
        FileReader::read($this->small, 1024);
    }

    public function benchReadSmallShared(): void
    {
        FileReader::read($this->small, 1024, FileReadLock::Shared);
    }

    public function benchReadSmallSharedNonBlocking(): void
    {
        FileReader::read($this->small, 1024, FileReadLock::SharedNonBlocking);
    }

    public function benchReadLarge(): void
    {
        FileReader::read($this->large, 1048576);
    }

    public function benchPrefixLarge(): void
    {
        FileReader::readPrefix($this->large, 8192);
    }

    public function benchHugeLimitSmallFile(): void
    {
        FileReader::read($this->small, PHP_INT_MAX);
    }

    public function benchReadUnlimited(): void
    {
        FileReader::read($this->large);
    }

    public function benchReadRange(): void
    {
        FileReader::readRange($this->large, 500000, 8192);
    }

    public function benchReadTail(): void
    {
        FileReader::readTail($this->large, 8192);
    }

    public function benchReadChunks(): void
    {
        foreach (FileReader::readChunks($this->large) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadSmallChunks(): void
    {
        foreach (FileReader::readChunks($this->large, 1024) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadByteChunks(): void
    {
        foreach (FileReader::readChunks($this->small, 1) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadOddChunks(): void
    {
        foreach (FileReader::readChunks($this->large, 8191) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadLines(): void
    {
        foreach (FileReader::readLines($this->lines, maxLineBytes: 1024) as $line) {
            strlen($line);
        }
    }
}
