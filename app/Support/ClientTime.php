<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Timestamps sent by clients (mobile app, offline outbox) usually carry an
 * offset ("...Z"). Eloquent stores a Carbon's wall-clock time without
 * converting it, so it must be moved into the application timezone first;
 * otherwise a UTC time is saved as local time (4 h off in Asia/Baku).
 */
final class ClientTime
{
    public static function parse(?string $value): ?Carbon
    {
        return $value === null || $value === '' ? null : Carbon::parse($value)->setTimezone(config('app.timezone'));
    }
}
