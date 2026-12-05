<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * A short calendar of the last seven days (newsroom time zone) for AI prompts, so the
 * research desk, writer and fact-checker look weekdays up instead of working them out.
 * Models get this wrong: a Saturday Dec. 5 execution was dated to Saturday Nov. 28 and
 * dropped as old news, and a source's "Wednesday" became "Thursday, Dec. 2".
 */
class NewsCalendar
{
    public static function block(?Carbon $now = null): string
    {
        $tz = config('app.display_timezone', 'America/New_York');
        $day = ($now ?? now())->copy()->setTimezone($tz)->startOfDay();

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $day->copy()->subDays($i);
            $days[] = $d->format('l') . ' = ' . $d->toDateString() . ($i === 0 ? ' (today)' : '');
        }

        return 'CALENDAR (' . $tz . ', last 7 days): ' . implode('; ', $days) . ".\n"
            . 'Look weekdays up here, never work them out. A weekday in a source means the latest such day on or '
            . 'before that source\'s publication date ("on Saturday" in a story published on a Saturday is that same '
            . 'day; "last Saturday" is the one before), unless the source says the day is still to come.';
    }
}
