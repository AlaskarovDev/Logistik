<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use RuntimeException;

class InvalidTransitionException extends RuntimeException
{
    public function __construct(public readonly OrderStatus $from, public readonly OrderStatus $to)
    {
        parent::__construct(__('Status ":from" → ":to" keçidi mümkün deyil.', ['from' => $from->getLabel(), 'to' => $to->getLabel()]));
    }
}
