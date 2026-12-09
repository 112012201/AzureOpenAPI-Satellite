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

    /**
     * Parse a START instant for a scheduled window.
     *
     * Accepted:
     *   - "2026-12-10 02:00[:00]", "2026-12-10", "2026/12/10 02:00"  (server timezone)
     *   - ISO 8601 with an explicit offset or Z: "2026-12-10T02:00:00+08:00"
     *   - a duration code meaning "that far from now": "3h", "1d", "1h30min"
     *
     * Naive input is read in the timezone PHP is configured with (the server's),
     * which is what "服务器时间" means here; the CLI prints the resolved instant
     * with its offset so the operator can see which clock it used.
     *
     * @param string   $text
     * @param int|null $now  epoch used as "now" (tests pass a fixed value)
     * @return int epoch
     * @throws \InvalidArgumentException
     */
    public static function parseInstant($text, $now = null)
    {
        $raw = trim((string) $text);
        if ($raw === '') {
            throw new \InvalidArgumentException('A start time is required, e.g. "2026-12-10 02:00" or 3h.');
        }

        $now = $now === null ? time() : (int) $now;
        $looksLikeDate = (bool) preg_match('#^\d{4}[-/]\d{1,2}[-/]\d{1,2}#', $raw);

        // A duration code (has a unit letter) is "that far from now".
        if (!$looksLikeDate && preg_match('/[a-z]/i', $raw) === 1) {
            return $now + self::parse($raw);
        }

        $formats = array(
            // The leading ! resets unspecified fields instead of inheriting "now",
            // so "2026-12-10" is midnight, not midnight with the current clock time.
            '!Y-m-d H:i:s',
            '!Y-m-d H:i',
            '!Y-m-d',
            '!Y/m/d H:i:s',
            '!Y/m/d H:i',
            '!Y/m/d',
            '!Y-m-d\TH:i:s',
            '!Y-m-d\TH:i',
        );

        // An ISO 8601 instant that carries its own offset (or Z) means exactly that
        // instant; reading it in the server's zone would move it by the offset.
        if ($looksLikeDate && preg_match('/T.*(?:Z|[+-]\d{2}:?\d{2})$/', $raw) === 1) {
            try {
                return (new \DateTimeImmutable($raw))->getTimestamp();
            } catch (\Throwable $e) {
                // fall through to the format list for a readable error
            }
        }

        $timezone = self::timezone();
        foreach ($formats as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $raw, $timezone);
            if (!$parsed instanceof \DateTimeImmutable) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            return $parsed->getTimestamp();
        }

        throw new \InvalidArgumentException(
            'Cannot read "' . $raw . '" as a time. Use "2026-12-10 02:00", an ISO 8601 instant with an offset, or a code such as 3h.'
        );
    }

    /**
     * The clock the server's wall time shows, which is what "服务器时间" means.
     *
     * The application pins PHP to UTC (bootstrap.php) for API timestamps, so using
     * PHP's default here would read "2026-12-10 02:00" as 02:00 UTC — eight hours
     * away from the 02:00 the operator sees in `date`. The OS zone is read from
     * /etc/timezone (Debian/Ubuntu) or the /etc/localtime symlink, and PHP's own
     * default is the fallback.
     *
     * @return \DateTimeZone
     */
    public static function timezone()
    {
        static $zone = null;
        if ($zone instanceof \DateTimeZone) {
            return $zone;
        }

        $candidates = array();
        $raw = @file_get_contents('/etc/timezone');
        if (is_string($raw)) {
            $candidates[] = trim($raw);
        }
        $link = @readlink('/etc/localtime');
        if (is_string($link) && preg_match('#zoneinfo/(.+)$#', $link, $match) === 1) {
            $candidates[] = $match[1];
        }

        $known = array_flip(\DateTimeZone::listIdentifiers());
        foreach ($candidates as $name) {
            if ($name !== '' && isset($known[$name])) {
                $zone = new \DateTimeZone($name);

                return $zone;
            }
        }

        $zone = new \DateTimeZone(date_default_timezone_get());

        return $zone;
    }

    /**
     * Format an epoch in the server's wall-clock zone, with its offset.
     */
    public static function formatInstant($epoch)
    {
        $instant = (new \DateTimeImmutable('@' . (int) $epoch))->setTimezone(self::timezone());

        return $instant->format('Y-m-d H:i:sP');
    }
}
