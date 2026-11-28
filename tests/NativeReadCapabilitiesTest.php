<?php

declare(strict_types=1);

it('delegates native reads without leaking dependency exceptions or native capability errors', function (string $function): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('proc_open is required.');
    }
    $path = tempnam(sys_get_temp_dir(), 'file-reader-native-');
    file_put_contents($path, 'data');
    try {
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=' . $function, __DIR__ . '/fixtures/unavailable-native-read.php', $path],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        expect(is_resource($process))->toBeTrue();
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, (string) $err);
        expect($out)->toContain('Unavailable read capability classified.');
    } finally {
        unlink($path);
    }
})->with(['fopen', 'fstat', 'stat', 'realpath', 'fclose', 'fread', 'feof', 'stream_get_meta_data']);
