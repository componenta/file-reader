<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fstat($handle): array|false
    {
        $stat = \fstat($handle);
        if ($stat !== false && \file_put_contents($_SERVER['argv'][1], 'ef', FILE_APPEND) !== 2) {
            throw new \LogicException('Could not grow fixture.');
        }
        return $stat;
    }
}
namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $method = $_SERVER['argv'][2];
    if ($method === 'readPrefix') {
        if (\Componenta\Stdlib\FileReader::readPrefix($_SERVER['argv'][1], 4) !== 'abcd') {
            throw new \LogicException('The prefix changed.');
        }
    } else {
        try {
            \Componenta\Stdlib\FileReader::read($_SERVER['argv'][1], 4);
            throw new \LogicException('Expected size limit.');
        } catch (\Componenta\Stdlib\Exception\FileSizeLimitException $error) {
            if ($error->maxBytes !== 4) {
                throw new \LogicException('Wrong limit.');
            }
        }
    }
    echo "Growth handled.\n";
}
