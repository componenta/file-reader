<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fread($handle, int $length): string|false
    {
        return '';
    }
}
namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    try {
        \Componenta\Stdlib\FileReader::{$_SERVER['argv'][2]}($_SERVER['argv'][1], 8192);
        throw new \LogicException('Expected stalled-read failure.');
    } catch (\Componenta\Stdlib\Exception\FileReadException $error) {
        if (!str_contains($error->getMessage(), 'no progress')) {
            throw new \LogicException('Wrong failure.', previous: $error);
        }
        echo "Stalled read rejected.\n";
    }
}
