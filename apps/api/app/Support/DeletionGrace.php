<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** How long somebody who asked for their account to be deleted can still take it back. */
final class DeletionGrace
{
    public static function endsAt(CarbonInterface $requestedAt): Carbon
    {
        // A new date, of Illuminate's class: addDays() would move the caller's.
        return Carbon::parse($requestedAt)->addDays(self::days());
    }

    /** Asked for at this moment or before, a deletion can no longer be cancelled. */
    public static function cutoff(): Carbon
    {
        return now()->subDays(self::days());
    }

    public static function days(): int
    {
        return (int) config('gdpr.purge_grace_days');
    }
}
