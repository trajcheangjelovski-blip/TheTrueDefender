<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Today's date and a small calendar, stated to the AI as fact.
 *
 * Models are unreliable at working out which weekday a date falls on, or what
 * "yesterday" means, from a bare YYYY-MM-DD. Every prompt that writes or checks
 * dates gets this block so the model looks weekdays up instead of guessing
 * (a "Tuesday, December 2" went out when Dec. 2, 2026 was a Wednesday).
 */
class DateContext
{
    public const DAYS_BACK = 14;

    public const DAYS_AHEAD = 7;

    public static function timezone(): string
    {
        return (string) config('app.display_timezone', 'America/New_York');
    }

    public static function block(?Carbon $now = null): string
    {
        $now = ($now ?? now())->copy()->setTimezone(self::timezone());
        $rows = [];
        for ($d = -self::DAYS_BACK; $d <= self::DAYS_AHEAD; $d++) {
            $day = $now->copy()->startOfDay()->addDays($d);
            $label = match ($d) { 0 => '  <- TODAY', -1 => '  <- yesterday', 1 => '  <- tomorrow', default => '' };
            $rows[] = '- ' . $day->format('Y-m-d') . ' = ' . $day->format('l, M. j, Y') . $label;
        }

        return "=== DATE CONTEXT (fact, not a source) ===\n"
            . 'TODAY: ' . $now->format('l, F j, Y g:i A T') . "\n"
            . 'CALENDAR (use it to look up weekdays; never work a weekday out yourself):' . "\n"
            . implode("\n", $rows) . "\n"
            . 'DATE RULES: write a weekday next to a date only if this calendar (or, for older dates, the source) '
            . 'gives that exact pairing; when unsure, write the date alone ("Dec. 2"). Use "today", "yesterday" or '
            . '"this week" only when it is true relative to TODAY above. A source\'s publication date is not the date '
            . 'of the event it describes. Keep every date with its own event: never move a weekday or date from one event '
            . '(an attack, a death, a filing, a deadline) to another. A source\'s bare weekday ("on Friday") is counted from '
            . 'THAT SOURCE\'s publication date, past or coming as its tense says; if unsure, write the weekday alone. '
            . 'Keep each year with its event ("died Nov. 13, 2025"; "filed Nov. 23" this year). A development first reported more than 7 days before TODAY is background: '
            . 'give its date and never present it as new.';
    }
}
