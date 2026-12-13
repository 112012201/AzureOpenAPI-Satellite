<?php

namespace SatApi\Data;

use SatApi\Config;
use SatApi\Http\SpacetrackClient;
use SatApi\Logger;
use SatApi\Support\Metrics;

/**
 * Primary-then-fallback source resolution for the TLE groups.
 *
 * Why primary/fallback and not a parallel merge of both providers:
 *
 *   Measurement on 2026-10-07 compared the same NORAD ids from CelesTrak and
 *   SpaceTrack. Weather: 71 of 72 objects had a byte-identical TLE epoch (the one
 *   difference was a single object whose epoch was 13 hours newer on SpaceTrack);
 *   amateur: 94 of 95 identical, to the second. The two providers deliver the same
 *   upstream data, so fetching both and choosing by epoch would double the request
 *   volume without making anything fresher. What actually differs is reachability:
 *   CelesTrak blocks an IP that downloads "excessively" (its own wording, restored
 *   automatically after two quiet hours) while SpaceTrack is credential-gated but
 *   not IP-blocked.
 *
 * So CelesTrak stays primary, SpaceTrack is the fallback, and the two only
 * complement each other for ids the primary did not return.
 */
final class SourceMerge
{
    /** @var SpacetrackClient|null */
    private static $spacetrack = null;

    /** @var array<string,string[]> per-process memo for groupIds() */
    private static $groupCache = array();

    /**
     * Source id => provider group name for the static membership list.
     */
    const GROUP_FOR_SOURCE = array(
        'weather' => 'weather',
        'amateur' => 'amateur',
        'amsat'   => 'amsat',
        'satnogs' => 'satnogs',
    );

    /** 测试用：丢掉已构造的客户端（配置可能在这之后才设好）。 */
    public static function resetSpacetrack()
    {
        self::$spacetrack = null;
    }

    private static function spacetrack()
    {
        if (self::$spacetrack === null) {
            self::$spacetrack = new SpacetrackClient();
        }

        return self::$spacetrack;
    }

    /**
     * The fallback provider for a source, or null when it has none.
     *
     * @return string|null
     */
    public static function fallbackProvider($sourceId)
    {
        $map = (array) Config::get('source_policy.fallback', array());

        return isset($map[$sourceId]) ? (string) $map[$sourceId] : null;
    }

    public static function primaryProvider($sourceId)
    {
        $map = (array) Config::get('source_policy.primary', array());

        return isset($map[$sourceId]) ? (string) $map[$sourceId] : null;
    }

    /**
     * Should this primary failure open a cooldown window?
     *
     * Decided from STRUCTURED fields (the HTTP status) rather than by matching digits
     * inside a free-text error string. That distinction is not academic: CelesTrak's
     * block first arrived as HTTP 403, then as a connection timeout after the host
     * stopped answering this IP at all. Both mean "do not keep trying", but only the
     * first carried a status code, so a pattern match against the message opened a
     * cooldown for the 403 case and none for the timeout -- leaving every warmup run
     * to wait out the full connect timeout, indefinitely, with no backoff.
     *
     * @param array $result the Http\Client result: ok, ms, error, and status when known
     * @return array{0:bool,1:int} [shouldCooldown, suggestedSeconds]
     */
    public static function classifyPrimaryFailure(array $result)
    {
        $status = isset($result['status']) ? (int) $result['status'] : 0;
        $error = strtolower((string) (isset($result['error']) ? $result['error'] : ''));

        // An explicit rate-limit or block answer.
        if ($status === 403 || $status === 429) {
            return array(true, 0);
        }
        if (preg_match('/\b(403|429)\b/', $error) === 1) {
            return array(true, 0);
        }

        // A transport-level failure: timeout, DNS, TLS, connection refused. Treat it
        // as a shorter block so an ordinary blip does not silence a healthy source for
        // two hours, while a genuinely unreachable host stops costing every run the
        // full timeout.
        if ($status === 0 && $error !== '') {
            return array(true, 900);
        }
        if (preg_match('/timeout|timed out|failed to connect|resolve host|connection refused|ssl/i', $error) === 1) {
            return array(true, 900);
        }

        return array(false, 0);
    }

    /**
     * Is the source currently in its "do not retry" cooldown?
     *
     * CelesTrak's block notice states access is restored automatically after two
     * hours of quiet. Retrying during the window only extends it, so the window is
     * recorded and respected.
     */
    public static function inCooldown($sourceId)
    {
        $store = \SatApi\Cache\Store::redisClient();
        $key = 'cooldown:' . $sourceId;
        if ($store !== false) {
            try {
                $until = $store->get($key);
                if ($until !== false && $until !== null && (int) $until > time()) {
                    return true;
                }

                return false;
            } catch (\Throwable $e) {
                // fall through to the file probe
            }
        }

        return is_file(self::cooldownFile($sourceId)) && (int) @file_get_contents(self::cooldownFile($sourceId)) > time();
    }

    public static function remainingCooldown($sourceId)
    {
        $store = \SatApi\Cache\Store::redisClient();
        if ($store !== false) {
            try {
                $until = (int) $store->get('cooldown:' . $sourceId);
                return max(0, $until - time());
            } catch (\Throwable $e) {
                // ignore
            }
        }
        $file = self::cooldownFile($sourceId);
        $until = is_file($file) ? (int) @file_get_contents($file) : 0;

        return max(0, $until - time());
    }

    /**
     * Record a cooldown window. Called when the primary answers 403/429.
     */
    public static function startCooldown($sourceId, $seconds = null, $reason = '')
    {
        $seconds = $seconds === null
            ? max(60, (int) Config::get('source_policy.block_cooldown', 7200))
            : max(60, (int) $seconds);
        $until = time() + $seconds;

        $store = \SatApi\Cache\Store::redisClient();
        if ($store !== false) {
            try {
                $store->setex('cooldown:' . $sourceId, $seconds, (string) $until);
            } catch (\Throwable $e) {
                // fall back to the file
            }
        }
        @file_put_contents(self::cooldownFile($sourceId), (string) $until, LOCK_EX);

        Logger::warning('source_cooldown_started', array(
            'source'  => $sourceId,
            'seconds' => $seconds,
            'until'   => gmdate('Y-m-d\TH:i:s\Z', $until),
            'reason'  => $reason,
        ));
    }

    public static function clearCooldown($sourceId)
    {
        $store = \SatApi\Cache\Store::redisClient();
        if ($store !== false) {
            try {
                $store->del('cooldown:' . $sourceId);
            } catch (\Throwable $e) {
                // ignore
            }
        }
        @unlink(self::cooldownFile($sourceId));
    }

    private static function cooldownFile($sourceId)
    {
        return Config::path('data/cooldown_' . preg_replace('/[^a-z0-9_]/i', '', (string) $sourceId));
    }

    /**
     * NORAD ids for a group, from conf/tle-groups.php.
     *
     * @return string[]
     */
    public static function groupIds($group)
    {
        if (isset(self::$groupCache[$group])) {
            return self::$groupCache[$group];
        }
        $file = Config::path('conf/tle-groups.php');
        self::$groupCache[$group] = array();
        if (is_file($file)) {
            $data = require $file;
            if (is_array($data) && isset($data[$group]['ids']) && is_array($data[$group]['ids'])) {
                self::$groupCache[$group] = array_map('strval', $data[$group]['ids']);
            }
        }
        if (self::$groupCache[$group] === array()) {
            // AMSAT and SatNOGS have no generated membership file: their group is
            // exactly the NORAD set in their last cached dataset. Reading the stale
            // copy is the point -- a source is stale precisely when this data exists
            // but could not be refreshed.
            $entry = \SatApi\Cache\Store::read('dataset:tle:' . $group, 'serialize');
            if ($entry !== null && isset($entry['value']) && is_array($entry['value'])) {
                foreach (array_keys($entry['value']) as $id) {
                    if (preg_match('/^[0-9]{1,9}$/', (string) $id) === 1) {
                        self::$groupCache[$group][] = (string) $id;
                    }
                }
            }
        }

        return self::$groupCache[$group];
    }

    /** Tests and long-lived workers: forget memoised membership lists. */
    public static function resetGroupCache()
    {
        self::$groupCache = array();
    }

    /**
     * Fetch a TLE group from SpaceTrack.
     *
     * @param string   $sourceId e.g. 'weather'
     * @param callable $parse    fn(string $raw, string $sourceId): array
     * @return array{ok:bool,records:array,error:string,detail:array}
     */
    public static function fetchViaSpacetrack($sourceId, callable $parse)
    {
        $group = isset(self::GROUP_FOR_SOURCE[$sourceId]) ? self::GROUP_FOR_SOURCE[$sourceId] : null;
        if ($group === null) {
            return array('ok' => false, 'records' => array(), 'error' => 'no group mapping for ' . $sourceId, 'detail' => array());
        }
        $ids = self::groupIds($group);
        if ($ids === array()) {
            return array('ok' => false, 'records' => array(), 'error' => 'empty group list for ' . $group, 'detail' => array());
        }

        $client = self::spacetrack();
        if (!$client->configured()) {
            return array('ok' => false, 'records' => array(), 'error' => 'spacetrack not configured', 'detail' => array());
        }

        $started = microtime(true);

        // 1. A local snapshot serves both groups: one GP response, stored once.
        //    Space-Track's policy asks for exactly this -- combine the selection,
        //    store the result locally, query at most once per hour.
        $snapshot = SpacetrackGp::snapshot();
        if ($snapshot !== null) {
            $records = self::sliceGroup($snapshot['body'], $sourceId, $ids, $parse);
            // Only merge when the snapshot actually contains this group. Merging
            // first made a weather/amateur snapshot look like a successful SatNOGS
            // fallback (the old cached records filled the empty slice).
            if ($records !== array()) {
                $records = self::mergeWithLocal($sourceId, $records);
                $ms = (int) round((microtime(true) - $started) * 1000);
                Metrics::upstream('spacetrack:' . $sourceId, true, $ms, '');

                return array(
                    'ok'      => true,
                    'records' => $records,
                    'error'   => '',
                    'detail'  => array(
                        'source' => 'snapshot',
                        'age'    => time() - $snapshot['fetched_at'],
                        'ms'     => $ms,
                        'ids'    => count($ids),
                    ),
                );
            }
        }

        // 2. No usable snapshot: this is where the one GP slot is claimed. If the
        //    interval has not elapsed or the clock is outside the window, the
        //    caller gets a clear "not due" instead of a quiet extra request.
        $claim = SpacetrackGp::claim();
        if (!$claim['ok']) {
            $ms = (int) round((microtime(true) - $started) * 1000);
            Metrics::upstream('spacetrack:' . $sourceId, false, $ms, $claim['reason']);
            Logger::info('spacetrack_gp_skipped', array(
                'source' => $sourceId,
                'reason' => $claim['reason'],
                'next'   => $claim['next'] > 0 ? gmdate('c', $claim['next']) : '',
            ));

            return array(
                'ok'      => false,
                'records' => array(),
                'error'   => 'spacetrack GP not due: ' . $claim['reason']
                    . ($claim['next'] > 0 ? ' (next ' . gmdate('c', $claim['next']) . ')' : ''),
                'detail'  => array('skipped' => true, 'next' => $claim['next']),
            );
        }

        // 3. ONE combined query for every fallback group, then sliced locally.
        //
        // A NORAD list is the precise query, but SpaceTrack answers 414 when the
        // URL is too long (measured 2026-12-13: 1,498 SatNOGS ids, 9.1 KB -> 414).
        // In that case use the incremental CREATION_DATE form the client already
        // documents: one request for everything created in the last day, merged
        // over the cached records so objects the window missed keep their old
        // elements instead of disappearing.
        $union = self::fallbackUnionIds();
        $maxIds = max(1, (int) Config::get('sources.spacetrack.max_ids', 400));
        $urlLen = 120 + strlen(implode(',', $union));
        $incremental = count($union) > $maxIds || $urlLen > 3600;
        if ($incremental) {
            $res = $client->incremental((float) Config::get('source_policy.spacetrack_incremental_days', 1), '3le');
        } else {
            $res = $client->tleForIds($union, '3le');
        }
        $ms = (int) round((microtime(true) - $started) * 1000);

        if (!$res['ok']) {
            if (in_array((int) $res['code'], array(401, 403), true)) {
                // Suspended or wrong credentials. Retrying now is both useless and
                // rude; the denial cools down before another login is attempted.
                SpacetrackGp::deny();
            } else {
                // A 200 with no records, a timeout or a 5xx are all "this is not
                // working right now"; back off for a while instead of spending the
                // next hourly slot on the same failure. Measured 2026-12-11: a
                // suspended account answers 200 with an empty body, which used to
                // look like a successful query and got retried on the next run.
                SpacetrackGp::deny(900);
            }
            Metrics::upstream('spacetrack:' . $sourceId, false, $ms, (string) $res['error']);

            return array(
                'ok'      => false,
                'records' => array(),
                'error'   => (string) $res['error'],
                'detail'  => array('ids' => count($union), 'ms' => $ms, 'code' => (int) $res['code']),
            );
        }

        SpacetrackGp::storeSnapshot($res['records'], $union);

        $records = self::sliceGroup($res['records'], $sourceId, $ids, $parse);
        if ($records === array()) {
            SpacetrackGp::deny(900);
            Metrics::upstream('spacetrack:' . $sourceId, false, $ms, 'no records for this group');

            return array(
                'ok'      => false,
                'records' => array(),
                'error'   => 'spacetrack returned no payload for this group',
                'detail'  => array('ids' => count($union), 'returned' => $res['count'], 'ms' => $ms),
            );
        }

        $records = self::mergeWithLocal($sourceId, $records);
        Metrics::upstream('spacetrack:' . $sourceId, true, $ms, '');

        return array(
            'ok'      => true,
            'records' => $records,
            'error'   => '',
            'detail'  => array(
                'source'   => 'query',
                'query'    => 1,
                'mode'     => $incremental ? 'incremental' : 'ids',
                'ids'      => count($union),
                'returned' => count($records),
                'ms'       => $ms,
            ),
        );
    }

    /**
     * Overlay SpaceTrack records on the cached copy, newest epoch wins.
     *
     * Needed for the incremental path: CREATION_DATE returns only objects whose
     * elements were created in the window, so replacing the dataset with that
     * response would delete every other satellite. It is also harmless for the
     * id-list path, where the response covers the group.
     *
     * @param array<string,array> $records
     * @return array<string,array>
     */
    private static function mergeWithLocal($sourceId, array $records)
    {
        $entry = \SatApi\Cache\Store::read('dataset:tle:' . $sourceId, 'serialize');
        if ($entry === null || !isset($entry['value']) || !is_array($entry['value'])) {
            return $records;
        }
        $merged = $entry['value'];
        foreach ($records as $norad => $record) {
            $key = (string) $norad;
            $newEpoch = (int) ($record['epoch_unix'] ?? 0);
            $oldEpoch = isset($merged[$key]['epoch_unix']) ? (int) $merged[$key]['epoch_unix'] : -1;
            if (!isset($merged[$key]) || $newEpoch >= $oldEpoch) {
                $merged[$key] = $record;
            }
        }

        return $merged;
    }

    /**
     * Union of every group that uses the SpaceTrack fallback, so one GP request
     * covers all of them.
     *
     * @return string[]
     */
    public static function fallbackUnionIds()
    {
        $union = array();
        foreach (array_keys(self::GROUP_FOR_SOURCE) as $group) {
            foreach (self::groupIds($group) as $id) {
                $union[(string) (int) $id] = true;
            }
        }
        $ids = array_keys($union);
        sort($ids, SORT_NUMERIC);

        return array_map('strval', $ids);
    }

    /**
     * Parse a GP 3le body and keep only the ids belonging to one group.
     *
     * @param string   $body
     * @param string   $sourceId
     * @param string[] $ids
     * @param callable $parse
     * @return array<string,array>
     */
    private static function sliceGroup($body, $sourceId, array $ids, callable $parse)
    {
        $all = $parse($body, $sourceId);
        if (!is_array($all) || $all === array()) {
            return array();
        }
        $allowed = array();
        foreach ($ids as $id) {
            $allowed[(int) $id] = true;
        }
        $out = array();
        foreach ($all as $norad => $record) {
            if (isset($allowed[(int) $norad])) {
                $out[$norad] = $record;
            }
        }

        return $out;
    }

    /**
     * Complement `$records` with ids SpaceTrack has that the primary did not
     * return. Only used after a successful primary fetch, so the primary stays
     * authoritative for every id it does provide.
     *
     * @param array<int,array> $records
     * @param callable         $parse
     * @return array{records:array,added:int,error:string}
     */
    public static function complementMissing($sourceId, array $records, callable $parse)
    {
        $group = isset(self::GROUP_FOR_SOURCE[$sourceId]) ? self::GROUP_FOR_SOURCE[$sourceId] : null;
        if ($group === null) {
            return array('records' => $records, 'added' => 0, 'error' => 'no group mapping');
        }
        $known = array();
        foreach ($records as $r) {
            $id = (string) ($r['norad_id'] ?? '');
            if ($id !== '') {
                $known[$id] = true;
            }
        }
        $missing = array();
        foreach (self::groupIds($group) as $id) {
            if (!isset($known[$id])) {
                $missing[] = $id;
            }
        }
        if ($missing === array()) {
            return array('records' => $records, 'added' => 0, 'error' => '');
        }
        if (count($missing) > max(1, (int) Config::get('sources.spacetrack.max_ids', 400))) {
            return array('records' => $records, 'added' => 0, 'error' => 'too many missing ids for one GP query');
        }

        $client = self::spacetrack();
        if (!$client->configured()) {
            return array('records' => $records, 'added' => 0, 'error' => 'spacetrack not configured');
        }

        $res = $client->tleForIds($missing, '3le');
        if (!$res['ok']) {
            return array('records' => $records, 'added' => 0, 'error' => (string) $res['error']);
        }
        $extra = $parse($res['records'], $sourceId);
        if ($extra === array()) {
            return array('records' => $records, 'added' => 0, 'error' => 'no parseable records for missing ids');
        }
        $added = 0;
        foreach ($extra as $r) {
            $id = (string) ($r['norad_id'] ?? '');
            if ($id !== '' && !isset($known[$id])) {
                $records[] = $r;
                $known[$id] = true;
                $added++;
            }
        }
        if ($added > 0) {
            Logger::info('source_complemented', array(
                'source' => $sourceId,
                'asked'  => count($missing),
                'added'  => $added,
            ));
        }

        return array('records' => $records, 'added' => $added, 'error' => '');
    }

    /**
     * Decide whether a primary result is worth keeping.
     *
     * A source that suddenly returns a fraction of its usual records is treated as
     * damaged rather than authoritative; that is what the shrink threshold is for.
     */
    public static function looksTruncated(array $records, $previousCount = null)
    {
        $threshold = (float) Config::get('source_policy.shrink_threshold', 0.5);
        if ($previousCount === null || $previousCount <= 0 || $records === array()) {
            return false;
        }

        return count($records) < ((int) $previousCount * $threshold);
    }

    /**
     * Record how many records a source produced, so the next run can detect a
     * suspicious shrink.
     */
    public static function rememberCount($sourceId, $count)
    {
        $file = Config::path('data/last_count_' . preg_replace('/[^a-z0-9_]/i', '', (string) $sourceId) . '.json');
        @file_put_contents($file, json_encode(array('count' => (int) $count, 'at' => time())), LOCK_EX);
    }

    public static function lastCount($sourceId)
    {
        $file = Config::path('data/last_count_' . preg_replace('/[^a-z0-9_]/i', '', (string) $sourceId) . '.json');
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['count'])) {
            return null;
        }

        return (int) $data['count'];
    }
}
