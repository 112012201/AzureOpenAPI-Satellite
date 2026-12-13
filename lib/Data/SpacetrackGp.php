<?php

namespace SatApi\Data;

use SatApi\Config;
use SatApi\Logger;

/**
 * Space-Track General Perturbations (GP) usage gate.
 *
 * WHY THIS EXISTS
 * ---------------
 * Space-Track suspended this deployment's account (2026-12-11) for querying the gp
 * class more than once per hour. The code at the time split the NORAD list into
 * chunks of 30 and issued one GP request per chunk -- 3 for weather plus 4 for
 * amateur in a single fallback, seven GP calls within a few seconds. Their policy
 * is one gp query per hour, combined into a single request, with results stored
 * locally, and queried 5-25 or 35-55 minutes past the hour (never at :00 or :30).
 *
 * This class is the single place that enforces all three, across every process
 * (cron, CLI and PHP-FPM):
 *
 *   - at most one GP query per `min_interval` (default 3600s), via an atomic
 *     stamp file + flock, so two workers cannot both win;
 *   - only inside the allowed minute window (default 5-25 and 35-55);
 *   - one combined query at a time, whose response is stored in a local snapshot
 *     that both fallback groups read until `snapshot_ttl` expires.
 *
 * A 401/403 from Space-Track (suspended account, wrong password) sets a denial
 * cooldown: retrying a suspended account is both useless and impolite.
 */
final class SpacetrackGp
{
    /** Query hours are skipped; a failed login must not be retried every run. */
    const DEFAULT_DENIED_TTL = 21600;

    /* ------------------------------------------------------------------ 状态 */

    /**
     * @return string
     */
    public static function stateDir()
    {
        $configured = (string) Config::get('sources.spacetrack.state_dir', 'data/state');
        if ($configured === '') {
            $configured = 'data/state';
        }
        $dir = ($configured[0] === '/' || preg_match('~^[A-Za-z]:[\\\\/]~', $configured) === 1)
            ? $configured
            : Config::path($configured);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $owner = @fileowner((string) Config::path('data'));
            if ($owner !== false && $owner > 0) {
                @chown($dir, $owner);
            }
        }

        return $dir;
    }

    private static function file($name)
    {
        return self::stateDir() . '/' . $name;
    }

    /* ---------------------------------------------------------------- 窗口 */

    /**
     * Allowed minutes past the hour: 5-25 and 35-55, inclusive.
     *
     * @param int|null $now
     * @return bool
     */
    public static function windowAllowed($now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $minute = (int) gmdate('i', $now);
        foreach (self::windows() as $window) {
            if ($minute >= $window[0] && $minute <= $window[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The next instant inside an allowed window (never later than +30 minutes).
     *
     * @param int|null $now
     * @return int
     */
    public static function nextAllowed($now = null)
    {
        $now = $now === null ? time() : (int) $now;
        if (self::windowAllowed($now)) {
            return $now;
        }
        $minutes = (int) gmdate('i', $now);
        foreach (self::windows() as $window) {
            if ($minutes < $window[0]) {
                return $now + (($window[0] - $minutes) * 60) - (int) gmdate('s', $now);
            }
        }

        // Past the last window: the next hour's first one.
        return $now + ((60 - $minutes) * 60) - (int) gmdate('s', $now) + (self::windows()[0][0] * 60);
    }

    /**
     * @return array<int,array{0:int,1:int}>
     */
    private static function windows()
    {
        $configured = Config::get('sources.spacetrack.windows', null);
        if (is_array($configured) && $configured !== array()) {
            $out = array();
            foreach ($configured as $window) {
                if (is_array($window) && count($window) === 2) {
                    $out[] = array(max(0, min(59, (int) $window[0])), max(0, min(59, (int) $window[1])));
                }
            }
            if ($out !== array()) {
                return $out;
            }
        }

        return array(array(5, 25), array(35, 55));
    }

    /* ------------------------------------------------------------------ 闸门 */

    /**
     * @return int last successful GP query (0 when never)
     */
    public static function lastQuery()
    {
        $file = self::file('spacetrack.gp.stamp');
        $raw = is_file($file) ? (int) @file_get_contents($file) : 0;

        return max(0, $raw);
    }

    /**
     * Earliest moment the next GP query may run, for logging and for callers that
     * want to answer "why not now" without touching the network.
     *
     * @param int|null $now
     * @return int
     */
    public static function nextDue($now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $min = max(60, (int) Config::get('sources.spacetrack.min_interval', 3600));
        $afterInterval = max($now, self::lastQuery() > 0 ? self::lastQuery() + $min : $now);
        $denied = self::deniedUntil();
        if ($denied > $afterInterval) {
            $afterInterval = $denied;
        }

        return max($afterInterval, self::nextAllowed($afterInterval));
    }

    /**
     * Claim the single GP slot for this interval.
     *
     * @param int|null $now
     * @return array{ok:bool,reason:string,next:int}
     */
    public static function claim($now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $lockPath = self::file('spacetrack.gp.lock');
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            // The CLI (root) may have created this file before the web user ever
            // touched it. flock() does not need write access, so a read handle is
            // enough to keep the gate honest for PHP-FPM as well.
            $lock = @fopen($lockPath, 'r');
        }
        if ($lock === false) {
            return array('ok' => false, 'reason' => 'cannot open the GP lock file', 'next' => 0);
        }
        @chmod($lockPath, 0664);
        self::claimOwnership($lockPath);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return array('ok' => false, 'reason' => 'another GP query is in flight', 'next' => $now + 60);
        }

        $denied = self::deniedUntil();
        if ($denied > $now) {
            flock($lock, LOCK_UN);
            fclose($lock);

            return array('ok' => false, 'reason' => 'Space-Track denied/suspended until ' . gmdate('c', $denied), 'next' => $denied);
        }

        $min = max(60, (int) Config::get('sources.spacetrack.min_interval', 3600));
        $last = self::lastQuery();
        if ($last > 0 && ($now - $last) < $min) {
            flock($lock, LOCK_UN);
            fclose($lock);

            return array(
                'ok'     => false,
                'reason' => 'last GP query was ' . ($now - $last) . 's ago (minimum ' . $min . 's)',
                'next'   => self::nextAllowed($last + $min),
            );
        }

        if (!self::windowAllowed($now)) {
            flock($lock, LOCK_UN);
            fclose($lock);

            return array(
                'ok'     => false,
                'reason' => 'outside the allowed window (minutes 5-25 and 35-55)',
                'next'   => self::nextAllowed($now),
            );
        }

        $stamp = self::file('spacetrack.gp.stamp');
        @file_put_contents($stamp, (string) $now, LOCK_EX);
        @chmod($stamp, 0644);
        self::claimOwnership($stamp);
        flock($lock, LOCK_UN);
        fclose($lock);

        return array('ok' => true, 'reason' => 'GP slot claimed', 'next' => $now + $min);
    }

    /* ---------------------------------------------------------------- 拒绝 */

    public static function deniedUntil()
    {
        $file = self::file('spacetrack.denied');
        if (!is_file($file)) {
            return 0;
        }
        $raw = (int) @file_get_contents($file);

        return $raw > time() ? $raw : 0;
    }

    /**
     * Remember a 401/403 so the next runs do not retry a suspended account.
     */
    public static function deny($seconds = null)
    {
        $ttl = $seconds === null ? (int) Config::get('sources.spacetrack.denied_ttl', self::DEFAULT_DENIED_TTL) : (int) $seconds;
        $ttl = max(60, $ttl);
        $file = self::file('spacetrack.denied');
        @file_put_contents($file, (string) (time() + $ttl), LOCK_EX);
        @chmod($file, 0644);
        self::claimOwnership($file);
        Logger::warning('spacetrack_denied', array('until' => gmdate('c', time() + $ttl), 'ttl' => $ttl));
    }

    /* ---------------------------------------------------------------- 快照 */

    /**
     * @return array{fetched_at:int,ids:array<int,string>,body:string}|null
     */
    public static function snapshot()
    {
        $meta = self::meta();
        if (empty($meta['exists']) || empty($meta['fresh'])) {
            return null;
        }
        $file = self::file('spacetrack.gp.json');
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['fetched_at'], $data['body'])) {
            return null;
        }
        $ttl = max(60, (int) Config::get('sources.spacetrack.snapshot_ttl', 21600));
        if ((int) $data['fetched_at'] + $ttl <= time()) {
            return null;
        }

        return array(
            'fetched_at' => (int) $data['fetched_at'],
            'ids'        => isset($data['ids']) && is_array($data['ids']) ? array_map('strval', $data['ids']) : array(),
            'body'       => (string) $data['body'],
        );
    }

    /**
     * Cheap description of the snapshot for the live board and /v1/health.
     *
     * The snapshot body can be megabytes after an incremental query, so the board
     * must not decode it just to read size/age. A small sidecar carries those facts;
     * an existing snapshot from before the sidecar is migrated on first read.
     *
     * @return array{exists:bool,fetched_at:int,bytes:int,ids_count:int,ttl:int,fresh:bool}
     */
    public static function meta()
    {
        $ttl = max(60, (int) Config::get('sources.spacetrack.snapshot_ttl', 21600));
        $metaFile = self::file('spacetrack.gp.meta.json');
        if (is_file($metaFile)) {
            $data = json_decode((string) @file_get_contents($metaFile), true);
            if (is_array($data) && isset($data['fetched_at'], $data['bytes'])) {
                $fetchedAt = (int) $data['fetched_at'];
                return array(
                    'exists'     => true,
                    'fetched_at' => $fetchedAt,
                    'bytes'      => (int) $data['bytes'],
                    'ids_count'  => isset($data['ids_count']) ? (int) $data['ids_count'] : 0,
                    'ttl'        => $ttl,
                    'fresh'      => $fetchedAt + $ttl > time(),
                );
            }
        }

        $file = self::file('spacetrack.gp.json');
        if (!is_file($file)) {
            return array('exists' => false, 'fetched_at' => 0, 'bytes' => 0, 'ids_count' => 0, 'ttl' => $ttl, 'fresh' => false);
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['fetched_at'], $data['body'])) {
            return array('exists' => false, 'fetched_at' => 0, 'bytes' => 0, 'ids_count' => 0, 'ttl' => $ttl, 'fresh' => false);
        }
        $fetchedAt = (int) $data['fetched_at'];
        $bytes = strlen((string) $data['body']);
        $idsCount = isset($data['ids']) && is_array($data['ids']) ? count($data['ids']) : 0;
        self::writeMeta($fetchedAt, $bytes, $idsCount);

        return array(
            'exists'     => true,
            'fetched_at' => $fetchedAt,
            'bytes'      => $bytes,
            'ids_count'  => $idsCount,
            'ttl'        => $ttl,
            'fresh'      => $fetchedAt + $ttl > time(),
        );
    }

    private static function writeMeta($fetchedAt, $bytes, $idsCount)
    {
        $file = self::file('spacetrack.gp.meta.json');
        $payload = json_encode(array(
            'fetched_at' => (int) $fetchedAt,
            'bytes'      => (int) $bytes,
            'ids_count'  => (int) $idsCount,
        ), JSON_UNESCAPED_SLASHES);
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, (string) $payload, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0644);
        self::claimOwnership($tmp);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /**
     * @param string   $body
     * @param string[] $ids
     * @return bool
     */
    public static function storeSnapshot($body, array $ids)
    {
        $file = self::file('spacetrack.gp.json');
        $fetchedAt = time();
        $payload = json_encode(array(
            'fetched_at' => $fetchedAt,
            'ids'        => array_values(array_map('strval', $ids)),
            'body'       => (string) $body,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return false;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        self::claimOwnership($tmp);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }
        self::claimOwnership($file);
        self::writeMeta($fetchedAt, strlen((string) $body), count($ids));
        Logger::info('spacetrack_gp_snapshot', array('ids' => count($ids), 'bytes' => strlen((string) $body)));

        return true;
    }

    /** 测试用：清掉全部闸门/快照状态。 */
    public static function reset()
    {
        foreach (array('spacetrack.gp.stamp', 'spacetrack.gp.json', 'spacetrack.gp.meta.json', 'spacetrack.denied') as $name) {
            @unlink(self::file($name));
        }
    }

    private static function claimOwnership($path)
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @fileowner((string) Config::path('data'));
        $group = @filegroup((string) Config::path('data'));
        if ($owner !== false && $owner > 0) {
            @chown($path, $owner);
            if ($group !== false && $group > 0) {
                @chgrp($path, $group);
            }
        }
    }
}
