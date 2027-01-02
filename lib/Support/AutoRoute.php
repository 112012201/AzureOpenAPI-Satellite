<?php

namespace SatApi\Support;

use SatApi\Config;

/**
 * Automatic API routing on the router hostnames.
 *
 * The router hostnames (sat.hamservice.net and the authskin entry points) serve
 * API requests by proxying them to the fastest healthy CDN node, with no 3xx.
 * This class probes the node hosts and publishes the winner for nginx:
 *   data/state/route-best.txt  ->  line 1 = node host or "origin", line 2 = epoch
 * nginx only routes while the timestamp is fresh; the origin is the fallback.
 */
final class AutoRoute
{
    /** CDN node hosts; the origin (sat-source) is the fallback, never a target here. */
    const NODES = array(
        'sat-edge.hamservice.net',
        'sat-tcdn.hamservice.net',
        'sat-anycdn.hamservice.net',
    );

    public static function stateFile()
    {
        return (string) Config::get('route.state_file', Config::path('data/state/route-best.txt'));
    }

    public static function ttl()
    {
        return max(30, (int) Config::get('route.ttl', 300));
    }

    /**
     * Time-to-first-byte of GET /v1/health on one node host.
     *
     * @return array{ok:bool,ms:int,code:int,error:string}
     */
    public static function probe($host, $timeoutMs = 2500)
    {
        $timeoutMs = max(300, (int) $timeoutMs);
        if (!function_exists('curl_init')) {
            return array('ok' => false, 'ms' => 0, 'code' => 0, 'error' => 'curl extension missing');
        }
        $started = microtime(true);
        $ch = curl_init('https://' . $host . '/v1/health?latency=' . bin2hex(random_bytes(4)));
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(1500, $timeoutMs),
            CURLOPT_SSL_VERIFYPEER => (bool) Config::get('http.verify_tls', true),
            CURLOPT_SSL_VERIFYHOST => (bool) Config::get('http.verify_tls', true) ? 2 : 0,
            CURLOPT_USERAGENT => (string) Config::get('http.user_agent', ''),
            CURLOPT_HTTPHEADER => array('Accept: application/json'),
        ));
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms = (int) round((microtime(true) - $started) * 1000);
        $err = (string) curl_error($ch);
        curl_close($ch);

        return array(
            'ok' => $body !== false && $code >= 200 && $code < 300,
            'ms' => $ms,
            'code' => $code,
            'error' => $err,
        );
    }

    /**
     * @param array<string,array> $probes
     * @return string best CDN host, or '' when none answered
     */
    public static function choose(array $probes)
    {
        $best = '';
        $bestMs = PHP_INT_MAX;
        foreach (self::NODES as $host) {
            $probe = isset($probes[$host]) ? $probes[$host] : null;
            if (!is_array($probe) || empty($probe['ok'])) {
                continue;
            }
            $ms = isset($probe['ms']) ? (int) $probe['ms'] : PHP_INT_MAX;
            if ($ms < $bestMs) {
                $best = $host;
                $bestMs = $ms;
            }
        }

        return $best;
    }

    /** Publish node host (or "origin") + timestamp for nginx. */
    public static function write($best, $at = null)
    {
        $file = self::stateFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $line = in_array($best, self::NODES, true) ? $best : 'origin';
        $at = $at === null ? time() : (int) $at;
        $ok = @file_put_contents($file, $line . "\n" . $at . "\n", LOCK_EX) !== false;
        @chmod($file, 0644);

        return $ok;
    }

    /** @return array{host:string,at:int}|null */
    public static function read()
    {
        $file = self::stateFile();
        if (!is_file($file)) {
            return null;
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || $lines === array()) {
            return null;
        }
        $host = trim((string) $lines[0]);
        $at = isset($lines[1]) ? (int) trim((string) $lines[1]) : 0;
        if ($host === '' || $at <= 0) {
            return null;
        }

        return array('host' => $host, 'at' => $at);
    }

    /** The node nginx should route to right now, or '' for local serving. */
    public static function current()
    {
        $state = self::read();
        if ($state === null || (time() - $state['at']) > self::ttl()) {
            return '';
        }

        return in_array($state['host'], self::NODES, true) ? $state['host'] : '';
    }

    /**
     * Probe every CDN node, publish the winner, and return the report.
     *
     * @return array{best:string,at:int,probes:array<string,array>}
     */
    public static function run()
    {
        $probes = array();
        foreach (self::NODES as $host) {
            $probes[$host] = self::probe($host);
        }
        $best = self::choose($probes);
        self::write($best);

        return array('best' => $best, 'at' => time(), 'probes' => $probes);
    }
}
