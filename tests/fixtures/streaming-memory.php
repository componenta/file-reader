<?php

declare(strict_types=1);

use Componenta\Stdlib\FileReader;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
if (ini_set('memory_limit', '12M') === false) {
    throw new RuntimeException('Cannot set the memory limit.');
}
$expected = 24 * 1024 * 1024;
$method = $_SERVER['argv'][2];
$iterator = $method === 'readChunks'
    ? FileReader::readChunks($_SERVER['argv'][1], 65536, $expected)
    : FileReader::readLines($_SERVER['argv'][1], $expected, 1024);
$count = 0;
$parts = 0;
foreach ($iterator as $part) {
    $length = strlen($part);
    if ($length !== ($method === 'readChunks' ? 65536 : 1024)) {
        throw new RuntimeException('Unexpected part length.');
    }
    $count += $length;
    $parts++;
}
if ($count !== $expected || $parts !== ($method === 'readChunks' ? 384 : 24576)
    || memory_get_peak_usage(true) >= $expected) {
    throw new RuntimeException('The file was not read within the expected memory bound.');
}
echo "Bounded memory verified.\n";
