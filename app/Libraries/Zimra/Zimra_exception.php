<?php

declare(strict_types=1);

namespace App\Libraries\Zimra;

use RuntimeException;

/**
 * A fiscal step that cannot happen now, with a message the shop can act on.
 */
class Zimra_exception extends RuntimeException
{
    public const WAIT        = 0;
    public const NOT_NEEDED  = 1;
    public const UNREACHABLE = 2;
}
