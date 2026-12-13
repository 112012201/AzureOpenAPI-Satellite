<?php

namespace SatApi\Data;

use SatApi\Cache\Store;
use SatApi\Config;

/**
 * One answer to "what is the fallback doing right now", for the status board,
 * /v1/health and the WebSocket feed.
 *
 * The board used to compute this inline from PHP on page load only, so the row
 * froze while every other row moved with the 1s frames. Centralising it keeps the
 * server-rendered first frame and the live frames from drifting apart.
 */
final class SpacetrackStatus
{
    const VENDOR_NAMES = array(
        'weather' => 'CelesTrak',
        'amateur' => 'CelesTrak',
        'amsat'   => 'AMSAT',
        'satnogs' => 'SatNOGS',
    );

    /**
     * @return array{state:string,class:string,vendor:string,size:int,age_seconds:int,ttl:int,fresh:bool,configured:bool,fetched_at:int}
     */
    public static function get()
    {
        $configured = (bool) Config::get('sources.spacetrack.enabled', false)
            && trim((string) Config::get('sources.spacetrack.identity', '')) !== ''
            && trim((string) Config::get('sources.spacetrack.password', '')) !== '';

        $meta = SpacetrackGp::meta();
        $fresh = $configured && !empty($meta['fresh']);
        $vendors = array();

        foreach ((array) Config::get('source_policy.fallback', array()) as $source => $provider) {
            if (strtolower((string) $provider) !== 'spacetrack') {
                continue;
            }
            $head = Store::readMeta('dataset:tle:' . $source);
            $storedAt = $head !== null && isset($head['meta']['stored_at']) ? (int) $head['meta']['stored_at'] : 0;
            $sourceTtl = $head !== null && isset($head['meta']['ttl']) ? (int) $head['meta']['ttl'] : 0;
            if ($storedAt === 0 || ($sourceTtl > 0 && time() - $storedAt >= $sourceTtl)) {
                $vendors[self::VENDOR_NAMES[$source] ?? ucfirst((string) $source)] = true;
            }
        }

        if ($vendors !== array()) {
            $state = 'REPLACE';
        } elseif ($fresh) {
            $state = 'PREPARE';
        } else {
            $state = 'IDLE';
        }

        $age = $fresh ? max(0, time() - (int) $meta['fetched_at']) : 0;

        return array(
            'state'       => $state,
            'class'       => strtolower($state),
            'vendor'      => $vendors !== array() ? 'Replace to ' . implode(', ', array_keys($vendors)) : 'No replace',
            'size'        => $fresh ? (int) $meta['bytes'] : 0,
            'age_seconds' => $age,
            'ttl'         => $fresh ? (int) $meta['ttl'] : 0,
            'fresh'       => $fresh,
            'configured'  => $configured,
            'fetched_at'  => $fresh ? (int) $meta['fetched_at'] : 0,
        );
    }
}
