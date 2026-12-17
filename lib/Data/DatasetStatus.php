<?php

namespace SatApi\Data;

use SatApi\Config;

/**
 * One State value for one dataset row.
 *
 * Order matters, and mirrors what an operator needs to know first:
 *   maintenance  -> PAUSED (the API is deliberately not serving it)
 *   last attempt -> ERROR / ERROR-STALE / ERROR-MISSING / ERROR-REPLACE
 *   no cache     -> MISSING
 *   not fresh or the refresh mechanism is broken -> STALE
 *   otherwise    -> FRESH
 */
final class DatasetStatus
{
    const SOURCE_FOR_LABEL = array(
        'celestrak_weather'    => 'weather',
        'celestrak_amateur'    => 'amateur',
        'amsat_tle'            => 'amsat',
        'satnogs_omm'          => 'satnogs',
        'satnogs_satellites'   => 'satnogs_satellites',
        'satnogs_transmitters' => 'satnogs_transmitters',
    );

    const MAINTENANCE_FOR_LABEL = array(
        'oif_merged'           => array('oif_merge'),
        'celestrak_weather'    => array('oif_weather'),
        'celestrak_amateur'    => array('oif_amateur'),
        'amsat_tle'            => array('oif_amsat'),
        'satnogs_omm'          => array('oif_satnogs'),
        'satnogs_satellites'   => array('satnogs_satellites'),
        'satnogs_transmitters' => array('satnogs_transmitters'),
    );

    /**
     * @param array<string,mixed> $entry       Store::inventory() row
     * @param array<string,mixed> $maintenance checks.maintenance from /v1/health
     * @return array{state:string,class:string,source:string}
     */
    public static function state($label, array $entry, array $maintenance = array())
    {
        $label = (string) $label;
        $source = isset(self::SOURCE_FOR_LABEL[$label]) ? self::SOURCE_FOR_LABEL[$label] : '';

        foreach (isset(self::MAINTENANCE_FOR_LABEL[$label]) ? self::MAINTENANCE_FOR_LABEL[$label] : array() as $id) {
            if (!empty($maintenance[$id]['enabled'])) {
                return array('state' => 'PAUSED', 'class' => 'paused', 'source' => $source);
            }
        }

        $exists = !empty($entry['exists']);
        $fresh = !empty($entry['fresh']);
        $mechanismOk = self::mechanismOk();

        if ($source !== '') {
            $last = RefreshState::get($source);
            if ($last !== null && empty($last['ok'])) {
                if ($last['scope'] === 'internal') {
                    return array('state' => 'ERROR', 'class' => 'error', 'source' => $source);
                }
                if (!empty($last['replaced'])) {
                    $stillReplacing = !empty($last['replaced_until'])
                        ? $last['replaced_until'] > time()
                        : SourceMerge::inCooldown($source);
                    if ($stillReplacing) {
                        return array('state' => 'ERROR/REPLACE', 'class' => 'error', 'source' => $source);
                    }
                    // Replacement window ended. A fresh cache is healthy again;
                    // an old cache still carries the upstream error.
                    if ($exists && !$fresh) {
                        return array('state' => 'ERROR/STALE', 'class' => 'error', 'source' => $source);
                    }
                    if (!$exists) {
                        return array('state' => 'ERROR/MISSING', 'class' => 'error', 'source' => $source);
                    }
                    // fall through to the normal fresh check (FRESH)
                } else {
                    return array(
                        'state' => $exists ? 'ERROR/STALE' : 'ERROR/MISSING',
                        'class' => 'error',
                        'source' => $source,
                    );
                }
            }
        }

        if (!$exists) {
            return array('state' => 'MISSING', 'class' => 'missing', 'source' => $source);
        }
        if (!$fresh || !$mechanismOk) {
            return array('state' => 'STALE', 'class' => 'stale', 'source' => $source);
        }

        return array('state' => 'FRESH', 'class' => 'fresh', 'source' => $source);
    }

    /**
     * Missing heartbeat is "unknown", not "broken": the first deploy has no file
     * yet, and marking every row STALE then would be a false alarm. Once a run has
     * written one, a failed or >90-minute-old run means the refresh mechanism is
     * not doing its job even if the cached bytes are still inside their TTL.
     */
    private static function mechanismOk()
    {
        $last = RefreshState::warmup();
        if ($last === null) {
            return true;
        }
        $maxAge = max(600, (int) Config::get('status.warmup_max_age', 5400));

        return $last['ok'] && time() - $last['finished_at'] <= $maxAge;
    }
}
