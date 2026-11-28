<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fstat($handle): array|false
    {
        $stat = \fstat($handle);
        if ($stat !== false && \file_put_contents($_SERVER['argv'][1], "c\n", FILE_APPEND) !== 2) {
            throw new \LogicException('Could not grow the file.');
        }
        return $stat;
    }
}
namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    use Componenta\Stdlib\FileReader;
    use Componenta\Stdlib\Exception\FileSizeLimitException;

    $iterator = $_SERVER['argv'][2] === 'readChunks'
        ? FileReader::readChunks($_SERVER['argv'][1], 2, 4)
        : FileReader::readLines($_SERVER['argv'][1], 4);
    $delivered = '';
    try {
        foreach ($iterator as $part) {
            $delivered .= $part;
        }
        throw new LogicException('Expected a growing-file failure.');
    } catch (FileSizeLimitException $error) {
        if ($error->maxBytes !== 4 || !str_starts_with("a\nb\n", $delivered)
            || ($_SERVER['argv'][2] === 'readChunks' && $delivered !== "a\nb\n")) {
            throw new LogicException('The iterator delivered bytes outside its limit.', previous: $error);
        }
    }
    echo "Iterator growth rejected.\n";
}
