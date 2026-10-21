<?php

namespace App\Services\Wms;

use RuntimeException;

class StockException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'stock_error')
    {
        parent::__construct($message);
    }
}
