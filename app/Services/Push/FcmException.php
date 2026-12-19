<?php

namespace App\Services\Push;

use RuntimeException;

/** Temporary or configuration failure while talking to FCM (the job is retried). */
class FcmException extends RuntimeException
{
}
