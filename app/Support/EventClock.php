<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Time of a state change in milliseconds. It always moves forward for one
 * record, so two changes in the same millisecond (or reported by a phone with
 * a slow clock) keep their real order.
 */
final class EventClock
{
    /** @param  CarbonInterface|null  $at  when it really happened, if reported later (offline app) */
    public static function next(?int $previous, ?CarbonInterface $at = null): int
    {
        $now = now()->getTimestampMs();
        $ms = $at === null ? $now : min($now, $at->getTimestampMs());

        return $previous === null ? $ms : max($ms, $previous + 1);
    }
}
