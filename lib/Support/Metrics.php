<?php

namespace SatApi\Support;

use SatApi\Config;

/**
 * Lightweight request/upstream telemetry persisted as a single JSON document.
 *
 * It powers the diagnostics in /v1/health and the dashboard in /v1/status
 * without requiring Prometheus or an external metrics service.
 */
final class Metrics
{
    /** @var array|null */
    private static $data = null;
    private static $dirty = false;
    private static $endpoint = 'unknown';

    public static function setEndpoint($name)
    {
        self::$endpoint = (string) $name;
    }

    public static function currentEndpoint()
    {
        return self::$endpoint;
    }

    private static function file()
    {
        return (string) Config::get('metrics.file', Config::path('data/metrics.json'));
    }

    /**
     * Reference to the in-memory document so writers mutate the real state
     * instead of a copy-on-write duplicate.
     *
     * @return array<string,mixed>
     */
    private static function &data()
    {
        if (self::$data === null) {
            self::load();
        }

        return self::$data;
    }

    private static function load()
    {
        $file = self::file();
        $data = null;
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }

        if ($data === null) {
            $data = array();
        }
        $data += array(
            'started_at' => time(),
            'version'    => (string) Config::get('service.version', ''),
            'endpoints'  => array(),
            'upstream'   => array(),
            'totals'     => array('requests' => 0, 'errors' => 0, 'bytes' => 0, 'ms_sum' => 0),
        );
        $data['totals'] += array('requests' => 0, 'errors' => 0, 'bytes' => 0, 'ms_sum' => 0);

        self::$data = $data;
    }

    /**
     * @return array<string,mixed>
     */
    public static function snapshot()
    {
        if (self::$data === null) {
            self::load();
        }

        return self::$data;
    }

    /**
     * Forget the in-memory copy so the next read comes from the file.
     *
     * A request process loads this once and then owns the numbers for the rest of
     * the request, which is correct for a request. A long-lived reader is the other
     * case: bin/ws-server.php boots once and samples every second, so without this
     * it would broadcast the totals it happened to boot with, and a status board
     * would show a request counter that never moves. Nothing is written here.
     */
    public static function reload()
    {
        self::$data = null;
        self::$dirty = false;
    }

    public static function record($endpoint, $status, $ms, $cacheStatus = '', $bytes = 0)
    {
        $data = &self::data();
        $endpoint = (string) $endpoint;

        if (!isset($data['endpoints'][$endpoint])) {
            $data['endpoints'][$endpoint] = array(
                'requests' => 0, 'errors' => 0, 'ms_sum' => 0, 'bytes' => 0, 'last_status' => 0,
                'last_seen' => 0, 'cache' => array(),
            );
        }
        $data['endpoints'][$endpoint]['requests']++;
        $data['endpoints'][$endpoint]['ms_sum'] += (int) $ms;
        $data['endpoints'][$endpoint]['bytes'] = (int) ($data['endpoints'][$endpoint]['bytes'] ?? 0) + (int) $bytes;
        $data['endpoints'][$endpoint]['last_status'] = (int) $status;
        $data['endpoints'][$endpoint]['last_seen'] = time();
        if ($status >= 400) {
            $data['endpoints'][$endpoint]['errors']++;
            $data['totals']['errors']++;
        }
        if ($cacheStatus !== '') {
            if (!isset($data['endpoints'][$endpoint]['cache'][$cacheStatus])) {
                $data['endpoints'][$endpoint]['cache'][$cacheStatus] = 0;
            }
            $data['endpoints'][$endpoint]['cache'][$cacheStatus]++;
        }

        $data['totals']['requests']++;
        $data['totals']['ms_sum'] += (int) $ms;
        $data['totals']['bytes'] += (int) $bytes;

        self::$dirty = true;
    }

    /**
     * Record the outcome of an upstream fetch.
     */
    public static function upstream($source, $ok, $ms = 0, $error = '')
    {
        $data = &self::data();
        if (!isset($data['upstream'][$source])) {
            $data['upstream'][$source] = array(
                'ok' => 0, 'fail' => 0, 'last_ms' => 0, 'last_ok_at' => 0, 'last_fail_at' => 0, 'last_error' => '',
            );
        }
        $data['upstream'][$source]['last_ms'] = (int) $ms;
        if ($ok) {
            $data['upstream'][$source]['ok']++;
            $data['upstream'][$source]['last_ok_at'] = time();
        } else {
            $data['upstream'][$source]['fail']++;
            $data['upstream'][$source]['last_fail_at'] = time();
            $data['upstream'][$source]['last_error'] = substr((string) $error, 0, 200);
        }

        self::recordTouch($source, (bool) $ok, (string) $error);
        self::$dirty = true;
    }

    /**
     * Where the last-touch timestamps live.
     *
     * The metrics document is rewritten whole at the end of every request, so a
     * request that loaded it before a long warmup can finish after it and put the
     * older copy back. That is how a successful CelesTrak fetch on 2026-12-12 still
     * showed "last get 2026-10-07". Timestamps the operator reads as a fact travel
     * in their own small file, updated read-modify-write under flock, and are
     * overlaid onto the summary.
     */
    private static function touchFile()
    {
        return (string) Config::get('metrics.touch_file', Config::path('data/state/upstream-last.json'));
    }

    /** @return array<string,array<string,mixed>> */
    private static function touches()
    {
        $file = self::touchFile();
        if (!is_file($file)) {
            return array();
        }
        $decoded = json_decode((string) @file_get_contents($file), true);

        return is_array($decoded) ? $decoded : array();
    }

    private static function recordTouch($source, $ok, $error)
    {
        $file = self::touchFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return;
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);

            return;
        }
        $raw = stream_get_contents($fh);
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            $data = array();
        }
        $entry = isset($data[$source]) && is_array($data[$source])
            ? $data[$source]
            : array('get' => 0, 'err' => 0, 'error' => '');
        if ($ok) {
            $entry['get'] = time();
        } else {
            $entry['err'] = time();
            $entry['error'] = substr((string) $error, 0, 200);
        }
        $data[$source] = $entry;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($data, JSON_UNESCAPED_SLASHES));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        @chmod($file, 0664);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $owner = @fileowner((string) Config::path('data'));
            if ($owner !== false && $owner > 0) {
                @chown($file, $owner);
            }
        }
    }

    public static function flush()
    {
        if (!self::$dirty || self::$data === null) {
            return;
        }
        $file = self::file();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $encoded = json_encode(self::$data, JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
        self::$dirty = false;
    }

    /**
     * Aggregated view for /v1/health.
     *
     * @return array<string,mixed>
     */
    public static function summary()
    {
        $data = self::snapshot();
        // Route ids used to be named after the route word (`tle_*`); traffic now
        // names the provider (or `oif_*` when no single provider answers). Merge the
        // historical keys into their current names so the board does not show both.
        $endpointAliases = array(
            'tle_modern' => 'oif_modern', 'tle_merge' => 'oif_merge', 'tle_merge_php' => 'oif_merge',
            'tle_source' => 'oif_source', 'tle_weather' => 'celestrak_weather',
            'tle_amateur' => 'celestrak_amateur', 'tle_amsat' => 'amsat_tle', 'tle_satnogs' => 'satnogs_omm',
            'satnogs_tle' => 'satnogs_omm',
        );
        $rawEndpoints = array();
        foreach ($data['endpoints'] as $name => $bucket) {
            $target = isset($endpointAliases[$name]) ? $endpointAliases[$name] : $name;
            if (!isset($rawEndpoints[$target])) {
                $rawEndpoints[$target] = array('requests' => 0, 'errors' => 0, 'ms_sum' => 0, 'cache' => array(), 'last_status' => 0, 'last_seen' => 0);
            }
            $rawEndpoints[$target]['requests'] += (int) $bucket['requests'];
            $rawEndpoints[$target]['errors'] += (int) $bucket['errors'];
            $rawEndpoints[$target]['ms_sum'] += (int) $bucket['ms_sum'];
            $rawEndpoints[$target]['last_status'] = (int) $bucket['last_status'];
            $rawEndpoints[$target]['last_seen'] = max((int) $rawEndpoints[$target]['last_seen'], (int) $bucket['last_seen']);
            foreach ((array) $bucket['cache'] as $outcome => $count) {
                $rawEndpoints[$target]['cache'][$outcome] = (int) (isset($rawEndpoints[$target]['cache'][$outcome]) ? $rawEndpoints[$target]['cache'][$outcome] : 0) + (int) $count;
            }
        }

        $endpoints = array();
        foreach ($rawEndpoints as $name => $bucket) {
            $requests = max(1, (int) $bucket['requests']);
            $endpoints[$name] = array(
                'requests'     => (int) $bucket['requests'],
                'errors'       => (int) $bucket['errors'],
                'avg_ms'       => round($bucket['ms_sum'] / $requests, 2),
                'cache'        => $bucket['cache'],
                'last_status'  => (int) $bucket['last_status'],
                'last_seen_at' => (int) $bucket['last_seen'],
            );
        }

        $totalRequests = max(1, (int) $data['totals']['requests']);

        // Normalise the upstream entries so a reader never has to guess which keys
        // an old metrics file happens to carry, and expose the moment of the last
        // failure as `last_error_at` (the status board's "last error time").
        $upstream = array();
        $touches = self::touches();
        foreach ((array) $data['upstream'] as $source => $bucket) {
            $bucket += array(
                'ok' => 0, 'fail' => 0, 'last_ms' => 0,
                'last_ok_at' => 0, 'last_fail_at' => 0, 'last_error' => '',
            );
            if (isset($touches[$source]['get'])) {
                $bucket['last_ok_at'] = max((int) $bucket['last_ok_at'], (int) $touches[$source]['get']);
            }
            if (isset($touches[$source]['err'])) {
                $bucket['last_fail_at'] = max((int) $bucket['last_fail_at'], (int) $touches[$source]['err']);
                if (!empty($touches[$source]['error'])) {
                    $bucket['last_error'] = (string) $touches[$source]['error'];
                }
            }
            $upstream[$source] = array(
                'ok'            => (int) $bucket['ok'],
                'fail'          => (int) $bucket['fail'],
                'last_ms'       => (int) $bucket['last_ms'],
                'last_ok_at'    => (int) $bucket['last_ok_at'],
                'last_fail_at'  => (int) $bucket['last_fail_at'],
                'last_get_at'   => (int) $bucket['last_ok_at'],
                'last_error_at' => (int) $bucket['last_fail_at'],
                'last_error'    => (string) $bucket['last_error'],
            );
        }

        return array(
            'started_at'     => (int) $data['started_at'],
            'uptime_seconds' => max(0, time() - (int) $data['started_at']),
            'totals'         => array(
                'requests' => (int) $data['totals']['requests'],
                'errors'   => (int) $data['totals']['errors'],
                'avg_ms'   => round($data['totals']['ms_sum'] / $totalRequests, 2),
                'bytes'    => (int) $data['totals']['bytes'],
            ),
            'endpoints' => $endpoints,
            'upstream'  => $upstream,
        );
    }
}
