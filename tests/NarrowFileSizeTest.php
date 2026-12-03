<?php

declare(strict_types=1);

use Componenta\Stdlib\Tests\Support\ReaderFixture;
use PHPUnit\Framework\Assert;

test('narrow file sizes cannot silently truncate ranges or return a false tail', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support is required.');
    }
    $path = tempnam(sys_get_temp_dir(), 'file-narrow-size-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame("Narrow file size contract verified.\n", ReaderFixture::run('narrow-file-size', $path));
    } finally {
        unlink($path);
    }
});
