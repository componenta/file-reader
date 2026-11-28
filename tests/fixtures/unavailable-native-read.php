<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    use Componenta\Stdlib\FileReader;
    use Componenta\Stdlib\Exception\FileReadException;

    try {
        FileReader::read($_SERVER['argv'][1]);
        throw new LogicException('Expected unavailable native capability to fail.');
    } catch (FileReadException $error) {
        if (!str_contains($error->getMessage(), 'unavailable')) {
            throw new LogicException('Wrong native capability failure.', previous: $error);
        }
        echo "Unavailable read capability classified.\n";
    }
}
