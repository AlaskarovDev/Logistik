<?php

namespace App\Services\Delivery;

use RuntimeException;

class DeliveryException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'delivery_error')
    {
        parent::__construct($message);
    }
}
