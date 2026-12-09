<?php

namespace SatApi\Support;

/**
 * Human time codes for maintenance windows.
 *
 * WHY A PARSER AND NOT MINUTES
 *   `--ttl=1800` is unambiguous and unreadable. The operator types the window they
 *   are thinking about ("two hours", "until tomorrow", "a week"), so the CLI takes
 *   `2h`, `1d`, `1w` and the composite `1y1mo1w1h1min1s`. A bare integer is still
 *   accepted as seconds, so every existing command keeps working.
 *
 * THE `m` PROBLEM
 *   `m` is month to some people and minute to others, and guessing produces a
 *   window that is 43,200× too long or too short with no error. `mo` and `min`
 *   are accepted without comment; a bare `m` is either resolved by the caller
 *   (the CLI asks on the console) or refused with a message that says what to
 *   type instead. It is never guessed.
 *
 * FIXED LENGTHS
 *   y = 365 d, mo = 30 d, w = 7 d, d = 24 h, h = 60 min, min = 60 s. Calendar
 *   months are not a duration; a maintenance window is not a subscription, so the
 *   fixed lengths are the honest ones and `until` is stored as an absolute epoch
 *   anyway — the end of the window does not drift when a month has 31 days.
 */
final class Duration
{
    /** Longest window the operator surface accepts: ten years. */
    const MAX_SECONDS = 315360000;

    /** Canonical unit => seconds. Aliases are folded into these. */
    const UNITS = array(
        'y'   => 31536000,
        'mo'  => 2592000,
        'w'   => 604800,
        'd'   => 86400,
        'h'   => 3600,
        'min' => 60,
        's'   => 1,
    );

    /** Aliases, longest spelling first so the match is greedy. */
    const ALIASES = array(
        'years' => 'y', 'year' => 'y', 'yrs' => 'y', 'yr' => 'y', 'y' => 'y',
        'months' => 'mo', 'month' => 'mo', 'mon' => 'mo', 'mo' => 'mo',
        'weeks' => 'w', 'week' => 'w', 'wks' => 'w', 'wk' => 'w', 'w' => 'w',
        'days' => 'd', 'day' => 'd', 'd' => 'd',
        'hours' => 'h', 'hour' => 'h', 'hrs' => 'h', 'hr' => 'h', 'h' => 'h',
        'minutes' => 'min', 'minute' => 'min', 'mins' => 'min', 'min' => 'min',
        'seconds' => 's', 'second' => 's', 'secs' => 's', 'sec' => 's', 's' => 's',
    );

    /**
     * Parse a time code into seconds.
     *
     * @param string        $code      e.g. "1y1mo1w1h1min1s", "2h", "1800"
     * @param callable|null $askMinute fn(int $count): string
     *                                 Returns "mo" or "min" for a bare `m`.
     *                                 When null, a bare `m` is an error.
     * @return int seconds
     * @throws \InvalidArgumentException when the code cannot be read unambiguously
     */
    public static function parse($code, $askMinute = null)
    {
        $raw = trim((string) $code);
        if ($raw === '') {
            throw new \InvalidArgumentException('A time code is required, e.g. 1h, 90min or 1y1mo1w1h1min1s.');
        }

        // A bare integer is seconds: the historical form, kept so existing
        // commands and scripts do not have to be rewritten.
        if (ctype_digit($raw)) {
            $seconds = (int) $raw;
            if ($seconds < 1) {
                throw new \InvalidArgumentException('A window must last at least one second.');
            }

            return $seconds;
        }

        $text = strtolower($raw);
        $length = strlen($text);
        $offset = 0;
        $total = 0;
        $seen = false;

        while ($offset < $length) {
            if (preg_match('/[\s,]+/A', $text, $gap, 0, $offset) === 1) {
                $offset += strlen($gap[0]);
                continue;
            }
            if (preg_match('/(\d+)\s*([a-z]+)/A', $text, $match, 0, $offset) !== 1) {
                throw new \InvalidArgumentException(
                    'Cannot read "' . $raw . '" at position ' . ($offset + 1)
                    . '. Use number+unit pairs such as 1h30min, or plain seconds.'
                );
            }

            $count = (int) $match[1];
            $unit = self::unitSeconds($match[2], $count, $askMinute);
            $total += $count * $unit;
            $offset += strlen($match[0]);
            $seen = true;
        }

        if (!$seen) {
            throw new \InvalidArgumentException('Cannot read "' . $raw . '" as a time code. Try 2h or 1d.');
        }
        if ($total < 1) {
            throw new \InvalidArgumentException('A window must last at least one second.');
        }
        if ($total > self::MAX_SECONDS) {
            throw new \InvalidArgumentException(
                'A window may last at most ' . self::format(self::MAX_SECONDS) . ' (ten years).'
            );
        }

        return $total;
    }

    /**
     * Seconds for one number+unit pair.
     *
     * @param string        $unit
     * @param int           $count
     * @param callable|null $askMinute
     * @return int
     */
    private static function unitSeconds($unit, $count, $askMinute)
    {
        $unit = strtolower($unit);

        if ($unit === 'm') {
            if ($askMinute === null) {
                throw new \InvalidArgumentException(
                    'The unit "m" is ambiguous: write "mo" for months or "min" for minutes.'
                );
            }
            $answer = strtolower(trim((string) call_user_func($askMinute, $count)));
            if ($answer === 'mo') {
                return self::UNITS['mo'];
            }
            if ($answer === 'min') {
                return self::UNITS['min'];
            }
            throw new \InvalidArgumentException('The unit "m" was not resolved: answer "mo" or "min".');
        }

        if (!isset(self::ALIASES[$unit])) {
            throw new \InvalidArgumentException(
                'Unknown unit "' . $unit . '". Allowed: y, mo, w, d, h, min, s.'
            );
        }

        return self::UNITS[self::ALIASES[$unit]];
    }

    /**
     * Render seconds back into a time code ("1h30min", "2d", "45s").
     *
     * Uses the same fixed lengths as the parser, so a value that came in as a
     * code renders as the same code unless it was over-specified (90min → 1h30min).
     */
    public static function format($seconds)
    {
        $left = max(0, (int) $seconds);
        if ($left === 0) {
            return '0s';
        }

        $parts = array();
        foreach (array('y' => 31536000, 'mo' => 2592000, 'w' => 604800, 'd' => 86400, 'h' => 3600, 'min' => 60) as $unit => $size) {
            if ($left >= $size) {
                $parts[] = intdiv($left, $size) . $unit;
                $left %= $size;
            }
        }
        if ($left > 0) {
            $parts[] = $left . 's';
        }

        return implode('', $parts);
    }
}
