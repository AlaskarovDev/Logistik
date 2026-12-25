<?php

namespace App\Support;

use App\Models\FinaxConnection;

/** What the panel shows to somebody who came from Finax. */
final class Finax
{
    public const BRAND = 'Finax Logistic';

    private const SESSION_KEY = 'finax_url';

    public static function startSession(FinaxConnection $connection): void
    {
        session([self::SESSION_KEY => $connection->finax_url]);
    }

    /** Address to go back to; null when the user signed in here directly. */
    public static function returnUrl(): ?string
    {
        return session(self::SESSION_KEY);
    }

    public static function brandName(): string
    {
        return self::returnUrl() !== null ? self::BRAND : (string) config('app.name');
    }
}
