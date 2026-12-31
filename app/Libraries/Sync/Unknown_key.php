<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use DomainException;

/**
 * The server answers, but has never seen this computer's key.
 */
class Unknown_key extends DomainException
{
}
