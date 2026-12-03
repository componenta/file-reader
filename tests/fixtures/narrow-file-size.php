<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    // Emulate the narrow-integer branch on a real file without allocating GiB.
    const PHP_INT_SIZE = 4;

    function fstat($handle): array|false
    {
        $stat = \fstat($handle);
        if ($stat !== false) {
            $stat['size'] = $GLOBALS['reportedSize'];
        }
        return $stat;
    }
}

