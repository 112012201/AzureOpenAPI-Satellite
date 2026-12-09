<?php

namespace SatApi\Api\Endpoints;

use SatApi\Cache\Store;
use SatApi\Config;
use SatApi\Http\Client;
use SatApi\Http\Request;
use SatApi\Http\Response;
use SatApi\Logger;
use SatApi\Support\Maintenance;
use SatApi\Support\Problem;

/**
 * Read-only pass-through to AMSAT's own status API (v1.5).
 *
 * This project does not resell, reshape or re-derive AMSAT data any more: the
 * previous /v1/amsat/* endpoints were our own API built on top of their HTML
 * page and JSON, which meant two different answers to the same question and a
 * second place to keep in sync. What is here instead is one route that names an
 * upstream document and returns it unchanged.
 *
 *   /v1/amsat/catalog  ->  https://status.amsat.org/api/v1/catalog.php
 *
 * Only GET is proxied, and only the seven read-only documents below. POST
 * /reports.php is deliberately absent: accepting observation reports from third
 * parties through our domain would make us the origin of data we cannot
 * attribute. The admin endpoint (gpdata-sync.php) is absent for the same reason.
 */
final class AmsatProxy
{
    /**
     * slug => upstream file. `sat-info` keeps the hyphenated spelling while the
     * upstream file uses an underscore, so both are written out explicitly.
     */
    const SOURCES = array(
        'catalog'    => 'catalog.php',
        'reports'    => 'reports.php',
        'summary'    => 'summary.php',
        'statuses'   => 'statuses.php',
        'health'     => 'health.php',
        'satellites' => 'satellites.php',
        'sat-info'   => 'sat_info.php',
    );

    /**
     * Query parameters each document actually accepts, transcribed from AMSAT's
     * published API. An unknown parameter is dropped rather than forwarded: the
     * upstream rejects some of its own unknown names with 400, and our cache key
     * must not fragment on noise.
     */
    const PARAMETERS = array(
        'catalog'    => array('name', 'include_stats'),
        'reports'    => array('name', 'hours', 'since', 'limit', 'include_superseded', 'cursor', 'callsign', 'grid_square', 'status'),
        'summary'    => array('hours'),
        'statuses'   => array(),
        'health'     => array(),
        'satellites' => array(),
        'sat-info'   => array('name', 'hours'),
    );

    /** Five minutes: AMSAT asks for no more than one poll per 5 minutes. */
    const TTL = 300;

    public static function handle(Request $request, array $params, array $route)
    {
        // Operator switch: the AMSAT surface is the one upstream this project
        // relays byte-for-byte, so when AMSAT is having a bad day the operator can
        // answer 503 with a Retry-After instead of 502 per request. Checked before
        // the document name so a maintained endpoint does not leak which documents
        // exist.
        Maintenance::enforce('amsat_api', $request);

        $slug = isset($params['document']) ? strtolower(trim((string) $params['document'])) : '';
        if (!isset(self::SOURCES[$slug])) {
            Problem::send(
                404,
                'Not Found',
                'Unknown AMSAT document "' . $slug . '". Available: ' . implode(', ', array_keys(self::SOURCES)) . '.',
                'not_found',
                array('parameter' => 'name')
            );
        }

        $url = self::upstreamUrl($slug, $request);
        $cacheKey = 'amsat:' . $slug . ':' . md5($url);

        $fetched = self::fetchBody($slug, $url);
        if ($fetched['error'] !== '') {
            Logger::warning('amsat_proxy_failed', array('document' => $slug, 'error' => $fetched['error']));
            Problem::send(
                502,
                'Bad Gateway',
                'AMSAT did not answer the request for "' . $slug . '": ' . $fetched['error'],
                'upstream_unavailable',
                array('parameter' => 'document')
            );
        }
        $body = $fetched['body'];
        $cacheStatus = $fetched['cache'];

        Response::raw(
            $body,
            'application/json; charset=utf-8',
            200,
            array(
                // Upstream sends no-store; we serve a 5-minute copy and say so,
                // which is the copy AMSAT's own guidelines describe as expected.
                'Cache-Control' => 'public, max-age=300',
                'X-Proxy'       => 'amsat:' . $slug,
                'X-Proxy-Cache' => $cacheStatus,
                // Attribution is a licence condition (CC BY 4.0), not a courtesy.
                'X-Data-License' => 'CC BY 4.0 — Satellite status data: AMSAT, https://status.amsat.org',
            )
        );
    }

    /**
     * Cached body for one document. Shared by the request path and by the
     * warmup job, so both read and fill exactly the same cache entry.
     *
     * @return array{body:string,cache:string,error:string}
     */
    public static function fetchBody($slug, $url)
    {
        $cacheKey = 'amsat:' . $slug . ':' . md5($url);
        $entry = Store::read($cacheKey, 'raw');
        $body = is_array($entry) && array_key_exists('value', $entry) ? (string) $entry['value'] : '';
        if ($body !== '') {
            return array('body' => $body, 'cache' => 'HIT', 'error' => '');
        }
        $result = Client::get($url, array('accept' => 'application/json', 'timeout' => 20));
        if (!$result['ok']) {
            return array('body' => '', 'cache' => 'MISS', 'error' => (string) $result['error']);
        }
        $body = (string) $result['body'];
        Store::write($cacheKey, $body, self::TTL, 'raw');

        return array('body' => $body, 'cache' => 'MISS', 'error' => '');
    }

    /**
     * Fill the cache for every proxied document. Used by `refresh --target=amsat-api`
     * and therefore by bin/warmup.sh.
     *
     * @return array{data:array<int,array>,cache:array,error:string}
     */
    public static function warmAll()
    {
        $rows = array();
        $errors = array();
        foreach (array_keys(self::SOURCES) as $slug) {
            $url = self::upstreamUrl($slug, new Request('GET', '/v1/amsat/' . $slug));
            $fetched = self::fetchBody($slug, $url);
            if ($fetched['error'] !== '') {
                $errors[] = $slug . ': ' . $fetched['error'];
                continue;
            }
            $rows[] = array('document' => $slug, 'bytes' => strlen($fetched['body']), 'cache' => $fetched['cache']);
        }

        return array(
            'data'   => $rows,
            'cache'  => array('status' => 'MISS', 'age' => 0, 'ttl' => self::TTL),
            'error'  => implode('; ', $errors),
        );
    }

    /**
     * Upstream URL with the documented parameters, sorted so two spellings of
     * the same request share one cache entry.
     */
    public static function upstreamUrl($slug, Request $request)
    {
        $base = rtrim((string) Config::get('amsat_api.base', 'https://status.amsat.org/api/v1/'), '/') . '/';
        $query = self::canonicalQuery($slug, $request);
        $url = $base . self::SOURCES[$slug];

        return $query === '' ? $url : $url . '?' . $query;
    }

    /**
     * @return string canonical query string, sorted by name
     */
    public static function canonicalQuery($slug, Request $request)
    {
        $allowed = isset(self::PARAMETERS[$slug]) ? self::PARAMETERS[$slug] : array();
        $pairs = array();
        foreach ($allowed as $name) {
            $value = $request->param($name, null);
            if ($value === null || $value === '') {
                continue;
            }
            if ($name === 'hours' || $name === 'limit') {
                $value = (string) (int) $value;
            } elseif ($name === 'include_stats' || $name === 'include_superseded') {
                $value = $request->bool($name, false) ? 'true' : 'false';
            }
            $pairs[$name] = $name . '=' . rawurlencode((string) $value);
        }
        ksort($pairs);

        return implode('&', $pairs);
    }
}
