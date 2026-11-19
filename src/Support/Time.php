<?php

namespace ErnestDefoe\Garrison\Support;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Timestamps that arrive from outside: an agent's report, a hand-edited setting.
 *
 * One place that decides what an unreadable time becomes (null), so the callers
 * cannot each swallow the parse failure their own way.
 */
final class Time
{
    /**
     * Parse a time, or null when it is empty or unreadable.
     */
    public static function parse(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (InvalidFormatException) {
            // An unreadable time costs only that field. Callers treat null as
            // "unknown": the rest of an agent's report, or the admin page that
            // shows a hand-edited setting, still goes through.
            return null;
        }
    }

    /**
     * 🚨 A time an AGENT sent, which also refuses Go's zero time.
     *
     * Go marshals its zero time as "0001-01-01T00:00:00Z": non-empty, and it
     * parses cleanly. Taken at face value it put "Started Dec 31, 0000" on a
     * status page and would file a console line under the year 1, where
     * nothing finds it again.
     */
    public static function fromAgent(mixed $raw): ?Carbon
    {
        $at = self::parse($raw);

        return $at !== null && $at->year > 2000 ? $at : null;
    }
}
