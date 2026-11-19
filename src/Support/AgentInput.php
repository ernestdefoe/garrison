<?php

namespace ErnestDefoe\Garrison\Support;

/**
 * Strings that arrive from a remote agent.
 */
final class AgentInput
{
    /**
     * 🚨 An agent's string, cut to the width of the column it goes into.
     *
     * The agent is a remote process and may send anything. MySQL in strict
     * mode and PostgreSQL REJECT an over-long value rather than truncating it,
     * so one long state detail would fail that agent's every poll with a 500,
     * and it would never receive a command again. Non-strings become null.
     */
    public static function clip(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
