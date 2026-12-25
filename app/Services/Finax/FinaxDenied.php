<?php

namespace App\Services\Finax;

use RuntimeException;

/** A refused Finax request: a stable code plus a message that is safe to show. */
class FinaxDenied extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 403)
    {
        parent::__construct($message);
    }
}
