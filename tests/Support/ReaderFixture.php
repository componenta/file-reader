<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests\Support;

use PHPUnit\Framework\Assert;

final class ReaderFixture
{
    public static function run(string $name, string ...$arguments): string
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/fixtures/' . $name . '.php', ...$arguments],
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
}
