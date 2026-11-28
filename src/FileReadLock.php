<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

/** FileReader's optional shared file-lock policy. */
enum FileReadLock
{
    /** Do not acquire a file lock. */
    case None;

    /** Wait for a shared lock. There is no reader-imposed timeout. */
    case Shared;

    /** Try to acquire a shared lock without waiting. */
    case SharedNonBlocking;
}
