<?php

namespace App\Services\Orders;

use RuntimeException;

/** The order has progressed past the point where its content may change. */
class OrderLockedException extends RuntimeException
{
}
