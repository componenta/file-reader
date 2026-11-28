<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Benchmarks;

use Componenta\Stdlib\FileReader;
use PhpBench\Attributes as Bench;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class FileReaderBench
{
    private string $small;
    private string $large;

    public function setUp(): void
    {
        $this->small = $this->fixture(1024);
        $this->large = $this->fixture(1048576);
    }

    public function tearDown(): void
    {
        unlink($this->small);
        unlink($this->large);
    }

    private function fixture(int $size): string
    {
        $path = tempnam(sys_get_temp_dir(), 'file-reader-bench-');
        if ($path === false) {
            throw new \RuntimeException('Cannot create fixture.');
        }
        if (file_put_contents($path, str_repeat('a', $size)) !== $size) {
            unlink($path);
            throw new \RuntimeException('Cannot write fixture.');
        }
        return $path;
    }

    public function benchReadSmall(): void
    {
        FileReader::read($this->small, 1024);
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
}
