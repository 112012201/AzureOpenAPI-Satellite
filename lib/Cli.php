<?php

namespace SatApi;

use SatApi\Cache\Store;
use SatApi\Data\CatalogAlias;
use SatApi\Data\Repository;
use SatApi\Data\TleAlias;
use SatApi\Support\AnnouncementBoard;
use SatApi\Support\AutoRoute;
use SatApi\Support\CdnStats;
use SatApi\Support\Duration;
use SatApi\Support\Maintenance;
use SatApi\Support\Metrics;

/**
 * CLI entry point: cache warmup, health self-check and cache maintenance.
 *
 * Usage:
 *   php index.php refresh [--target=tle|weather|amateur|amsat|satnogs|satellites|transmitters|amsat-status|all]
 *   php index.php reload  [--target=...]   (same targets; ignores TTL and overwrites)
 *   php index.php warmup
 *   php index.php health [--json]
 *   php index.php prune
 *   php index.php maintenance --enable=<endpoint>|--disable=<endpoint> [--message=...] [--ttl=1h]
 *     --ttl takes a time code (1y1mo1w1h1min1s) or plain seconds; a bare "m" is
 *     resolved by asking on this console, because it is month to some people and
 *     minute to others.
 *
 * The historical `php tle_merge.php` / `php xxx.php refresh` invocations keep
 * working: the legacy shims forward to this runner.
 */
final class Cli
{
    public static function run(array $argv)
    {
        $command = isset($argv[1]) ? (string) $argv[1] : 'help';
        $options = self::parseOptions(array_slice($argv, 2));

        // Legacy invocation: `php tle_weather.php refresh`
        if (defined('SATAPI_LEGACY_ROUTE')) {
            $command = $command === 'refresh' || $command === 'warmup' ? 'refresh' : $command;
            if (!isset($options['target'])) {
                $options['target'] = self::targetForLegacyRoute(SATAPI_LEGACY_ROUTE);
            }
        }

        switch ($command) {
            case 'refresh':
            case 'warmup':
                return self::refresh($options);
            case 'reload':
                return self::reload($options);
            case 'health':
                return self::health($options);
            case 'prune':
                return self::prune($options);
            case 'maintenance':
                return self::maintenance($options);
            case 'announcements':
            case 'announcement':
            case 'announce':
                return self::announcements($options);
            case 'cdnstats':
            case 'cdn-stats':
            case 'stats':
                return self::cdnStats($options);
            case 'alias':
            case 'aliases':
            case 'alias-refresh':
                return self::alias($options);
            case 'route':
            case 'auto-route':
                return self::autoRoute($options);
            case 'help':
            case '--help':
            case '-h':
            default:
                return self::help();
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function parseOptions(array $args)
    {
        $options = array('targets' => array());
        // Options that take a value also accept "--opt value": "--pre 2026-12-10 02:00"
        // is the form an operator types, and the first word of it looks like a
        // positional argument to a parser that only understands "=".
        $valueOptions = array('pre', 'ttl', 'message', 'enable', 'disable', 'source', 'target', 'targets');
        $args = array_values($args);
        $total = count($args);
        for ($i = 0; $i < $total; $i++) {
            $arg = $args[$i];
            if (strpos($arg, '--') !== 0) {
                continue;
            }
            $arg = substr($arg, 2);
            $value = true;
            if (strpos($arg, '=') !== false) {
                list($arg, $value) = explode('=', $arg, 2);
            } elseif (in_array($arg, $valueOptions, true) && $i + 1 < $total && strpos($args[$i + 1], '--') !== 0) {
                $value = $args[++$i];
            }
            if ($arg === 'target' || $arg === 'targets') {
                foreach (explode(',', (string) $value) as $target) {
                    $target = trim($target);
                    if ($target !== '') {
                        $options['targets'][] = $target;
                    }
                }
                $options['target'] = $value;
                continue;
            }
            $options[$arg] = $value;
        }

        return $options;
    }

    private static function targetForLegacyRoute($route)
    {
        $map = array(
            'tle_merge'            => 'tle',
            'tle_weather'          => 'weather',
            'tle_amateur'          => 'amateur',
            'tle_amsat'            => 'amsat',
            'tle_satnogs'          => 'satnogs',
            'satnogs_satellites'   => 'satellites',
            'satnogs_transmitters' => 'transmitters',
            'health'               => 'health',
            'status'               => 'health',
        );

        return isset($map[$route]) ? $map[$route] : 'tle';
    }

    private static function refresh(array $options)
    {
        $targets = !empty($options['targets']) ? $options['targets'] : array('tle', 'satellites', 'transmitters', 'amsat-api');
        if (!empty($options['target']) && !is_array($options['target']) && $options['target'] !== true) {
            $targets = array();
            foreach (explode(',', (string) $options['target']) as $target) {
                $targets[] = trim($target);
            }
        }
        $targets = array_values(array_filter($targets, 'strlen'));

        $tleIds = array();
        $dataSets = array();
        foreach ($targets as $target) {
            switch ($target) {
                case 'tle':
                    $tleIds = array_merge($tleIds, Repository::TLE_SOURCES);
                    break;
                case 'all':
                    $dataSets[] = 'amsat-api';
                    // `all` used to fall through to the `tle` case, so a "refresh
                    // everything" silently left satellites, transmitters and the
                    // AMSAT status page on whatever old copy they already had. It now
                    // means every dataset, which is what the word promises.
                    $tleIds = array_merge($tleIds, Repository::TLE_SOURCES);
                    $dataSets = array_merge($dataSets, array('satnogs_satellites', 'satnogs_transmitters'));
                    break;
                case 'weather':
                case 'amateur':
                case 'amsat':
                case 'satnogs':
                    $tleIds[] = $target;
                    break;
                case 'satellites':
                    $dataSets[] = 'satnogs_satellites';
                    break;
                case 'transmitters':
                    $dataSets[] = 'satnogs_transmitters';
                    break;
                case 'amsat-api':
                    // Read-only proxy of AMSAT's own API: warm each document
                    // through the same cache entry the request path reads.
                    $dataSets[] = 'amsat-api';
                    break;
                case 'health':
                    break;
                default:
                    self::log('Unknown target "' . $target . '", skipping.');
            }
        }

        $report = array('started_at' => gmdate('Y-m-d\TH:i:s\Z'), 'tle' => array(), 'datasets' => array());
        $failed = 0;

        if (!empty($tleIds)) {
            $summary = Repository::refresh(array_values(array_unique($tleIds)));
            foreach ($summary as $id => $result) {
                $report['tle'][$id] = $result;
                self::log(sprintf('  tle/%-9s %-4s %6d records  %5d ms  %s', $id, $result['ok'] ? 'ok' : 'FAIL', $result['count'], $result['ms'], $result['error']));
                if (!$result['ok']) {
                    $failed++;
                }
            }
        }

        foreach ($dataSets as $datasetId) {
            $started = microtime(true);
            if ($datasetId === 'amsat-api') {
                $result = \SatApi\Api\Endpoints\AmsatProxy::warmAll();
            } else {
                $result = Repository::dataset($datasetId, true);
            }
            $count = is_array($result['data']) ? count($result['data']) : 0;
            $ok = $count > 0 && empty($result['error']);
            $ms = (int) round((microtime(true) - $started) * 1000);
            $report['datasets'][$datasetId] = array('ok' => $ok, 'count' => $count, 'error' => $result['error'], 'ms' => $ms);
            self::log(sprintf('  %-22s %-4s %6d records  %5d ms  %s', $datasetId, $ok ? 'ok' : 'FAIL', $count, $ms, $result['error']));
            if (!$ok) {
                $failed++;
            }
        }

        $report['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $report['failed'] = $failed;

        if (!empty($options['json'])) {
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        }

        Metrics::flush();

        return $failed === 0 ? 0 : 1;
    }

    /**
     * Hot reload: re-pull every source and OVERWRITE the cached copy.
     *
     * Distinct from `refresh` in one way that matters operationally: `refresh`
     * skips a source whose cache is still fresh, so running it after a bad deploy
     * is a no-op. `reload` ignores TTL by construction (Repository::reloadAll) and
     * rebuilds the prepared snapshot from the new data.
     *
     * @return int exit code
     */
    private static function reload(array $options)
    {
        $only = self::datasetIds(self::targetList($options));

        // An unresolvable target must NOT fall through to "reload everything".
        // Repository::reloadAll(array()) means all by contract, so a typo reaching it
        // turned `--target=bogus` into a full seven-source sweep -- measured: it ran a
        // 24s reload against every upstream. Failing here makes the typo cost nothing.
        if ($only === array()) {
            self::log('FAIL: no valid target.');
            self::log('targets: all, ' . implode(', ', Repository::DATASETS));

            return 2;
        }

        $report = Repository::reloadAll($only);

        if (!empty($report['locked'])) {
            self::log('FAIL: ' . $report['error']);

            return 1;
        }

        foreach ((array) (isset($report['datasets']) ? $report['datasets'] : array()) as $id => $entry) {
            self::log(sprintf(
                '  %-22s %-4s %6d records  %5d ms  written=%-7s %s',
                $id,
                !empty($entry['ok']) ? 'ok' : 'FAIL',
                isset($entry['count']) ? (int) $entry['count'] : 0,
                isset($entry['ms']) ? (int) $entry['ms'] : 0,
                isset($entry['written']) && $entry['written'] !== '' ? $entry['written'] : '-',
                isset($entry['error']) ? (string) $entry['error'] : ''
            ));
        }

        if (isset($report['prepared']) && is_array($report['prepared'])) {
            $stats = $report['prepared'];
            self::log(sprintf(
                '  preprocessed: %d in, %d out, %d merged, %d dropped, %d completed, %d checksum failures (%d ms)',
                isset($stats['input_records']) ? $stats['input_records'] : 0,
                isset($report['merged_count']) ? $report['merged_count'] : 0,
                isset($stats['duplicates_merged']) ? $stats['duplicates_merged'] : 0,
                (isset($stats['dropped_invalid']) ? $stats['dropped_invalid'] : 0)
                    + (isset($stats['dropped_norad']) ? $stats['dropped_norad'] : 0),
                isset($stats['norad_completed']) ? $stats['norad_completed'] : 0,
                isset($stats['checksum_failed']) ? $stats['checksum_failed'] : 0,
                isset($report['elapsed_ms']) ? $report['elapsed_ms'] : 0
            ));
        }

        if (!empty($report['time_limit_reached'])) {
            self::log('WARN: time limit reached; skipped ' . implode(', ', (array) (isset($report['skipped']) ? $report['skipped'] : array())));
        }

        self::log(($report['ok'] ? 'ok' : 'FAIL') . ': reload finished in '
            . (isset($report['elapsed_ms']) ? (int) $report['elapsed_ms'] : 0) . ' ms, '
            . (isset($report['failed']) ? (int) $report['failed'] : 0) . ' failed');

        if (!empty($options['json'])) {
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        }

        Metrics::flush();

        return $report['ok'] ? 0 : 1;
    }

    /**
     * @return string[]
     */
    private static function targetList(array $options)
    {
        $targets = !empty($options['targets']) ? $options['targets'] : array('all');
        if (!empty($options['target']) && !is_array($options['target']) && $options['target'] !== true) {
            $targets = array();
            foreach (explode(',', (string) $options['target']) as $target) {
                $targets[] = trim($target);
            }
        }

        return array_values(array_filter($targets, 'strlen'));
    }

    /**
     * Translate CLI target names to the dataset ids Repository knows.
     *
     * @param string[] $targets
     * @return string[]
     */
    private static function datasetIds(array $targets)
    {
        $map = array(
            'weather'            => array('weather'),
            'amateur'            => array('amateur'),
            'amsat'              => array('amsat'),
            'satnogs'            => array('satnogs'),
            'satellites'         => array('satnogs_satellites'),
            'satnogs_satellites' => array('satnogs_satellites'),
            'transmitters'       => array('satnogs_transmitters'),
            'satnogs_transmitters' => array('satnogs_transmitters'),
        );

        $out = array();
        foreach ($targets as $target) {
            $target = strtolower(trim((string) $target));
            if ($target === 'all' || $target === '') {
                return Repository::DATASETS;
            }
            if ($target === 'tle') {
                $out = array_merge($out, Repository::TLE_SOURCES);
                continue;
            }
            if (isset($map[$target])) {
                $out = array_merge($out, $map[$target]);
                continue;
            }
            self::log('Unknown target "' . $target . '", skipping.');
        }

        return array_values(array_unique($out));
    }

    private static function health(array $options)
    {
        $health = \SatApi\Api\Endpoints\System::collect();
        if (!empty($options['json'])) {
            echo json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        } else {
            self::log('overall: ' . $health['overall']);
            self::log('redis:   ' . $health['checks']['redis']);
            foreach ($health['checks']['cache_files'] as $name => $entry) {
                self::log(sprintf(
                    '  %-22s %-8s age=%-12s size=%s',
                    $name,
                    $entry['exists'] ? ($entry['fresh'] ? 'fresh' : 'stale') : 'missing',
                    $entry['exists'] ? $entry['age_human'] : '-',
                    $entry['exists'] ? $entry['size'] . 'B' : '-'
                ));
            }
        }

        return $health['overall'] === 'critical' ? 1 : 0;
    }

    private static function prune(array $options)
    {
        $removed = 0;
        $dir = (string) Config::get('ratelimit.dir');
        if (is_dir($dir)) {
            foreach ((array) glob($dir . '/*.json') as $file) {
                if (is_file($file) && filemtime($file) < time() - 7200) {
                    @unlink($file);
                    $removed++;
                }
            }
        }

        $logDir = (string) Config::get('logs.dir');
        if (is_dir($logDir)) {
            foreach ((array) glob($logDir . '/*.log.[0-9]') as $file) {
                if (is_file($file) && filemtime($file) < time() - 30 * 86400) {
                    @unlink($file);
                    $removed++;
                }
            }
        }

        self::log('pruned ' . $removed . ' stale files');

        return 0;
    }

    private static function maintenance(array $options)
    {
        $preRaw = null;
        if (array_key_exists('pre', $options)) {
            if (!is_string($options['pre']) || trim($options['pre']) === '') {
                self::log('FAIL: --pre needs a start time, e.g. --pre="2026-12-10 02:00" or --pre=3h');

                return 2;
            }
            $preRaw = trim($options['pre']);
        }

        $endpoint = null;
        $enabled = null;
        if (isset($options['enable'])) {
            $endpoint = (string) $options['enable'];
            $enabled = true;
        } elseif (isset($options['disable'])) {
            $endpoint = (string) $options['disable'];
            $enabled = false;
        }

        $startAt = 0;
        if ($preRaw !== null) {
            if ($enabled === false) {
                self::log('FAIL: --pre cannot be combined with --disable.');

                return 2;
            }
            $enabled = true;
            // No endpoint parameter means "every endpoint"; the operator asked for
            // the site to go into maintenance, not for one route to wait.
            if ($endpoint === null) {
                $endpoint = 'all';
            }
            try {
                $startAt = Duration::parseInstant($preRaw);
            } catch (\InvalidArgumentException $e) {
                self::log('FAIL: ' . $e->getMessage());

                return 2;
            }
            if ($startAt <= time()) {
                self::log('FAIL: the start time ' . Duration::formatInstant($startAt)
                    . ' is not in the future (server time ' . Duration::formatInstant(time()) . ').');

                return 2;
            }
        }

        if ($endpoint === null || $enabled === null) {
            self::log('usage: php index.php maintenance --enable=<endpoint>|--disable=<endpoint> [--message=...] [--ttl=1h]');
            self::log('       php index.php maintenance --pre=<time> [--enable=<endpoint>|--enable=all] [--message=...] [--ttl=...]');
            self::log('--ttl: 1y 1mo 1w 1d 1h 1min 1s, composites like 1y1mo1w1h1min1s, or plain seconds; omit for long-term with --pre');
            self::log('--pre: server time ("2026-12-10 02:00", ISO 8601 with offset) or a code such as 3h');
            self::log('endpoints: all, ' . implode(', ', Maintenance::ENDPOINTS));

            return 2;
        }

        // `all` expands to every known endpoint (same contract as the HTTP API).
        $targets = strtolower($endpoint) === 'all' ? Maintenance::ENDPOINTS : array($endpoint);
        $invalid = array();
        foreach ($targets as $target) {
            if (!Maintenance::isKnown($target)) {
                $invalid[] = $target;
            }
        }
        if (!empty($invalid)) {
            self::log('FAIL: unknown endpoint(s): ' . implode(', ', $invalid));
            self::log('endpoints: all, ' . implode(', ', Maintenance::ENDPOINTS));

            return 2;
        }

        $message = isset($options['message']) ? (string) $options['message'] : '';

        $ttl = 3600;
        $longTerm = false;
        if ($enabled) {
            if ($preRaw !== null && !isset($options['ttl'])) {
                // A scheduled window with no TTL is a long-term one: it starts at
                // the clock time and stays until someone disables it.
                $ttl = 0;
                $longTerm = true;
            } else {
                $rawTtl = isset($options['ttl']) && $options['ttl'] !== true ? (string) $options['ttl'] : '1h';
                try {
                    $ttl = Duration::parse($rawTtl, static function ($count) {
                        return self::askMinuteOrMonth($count);
                    });
                } catch (\InvalidArgumentException $e) {
                    self::log('FAIL: ' . $e->getMessage());

                    return 2;
                }
            }
        }

        // Refuse to schedule over a window that is already running: the operator
        // would otherwise silently replace a live outage page with a future one.
        if ($preRaw !== null) {
            foreach ($targets as $target) {
                $current = Maintenance::status($target);
                if ($current !== null) {
                    self::log('FAIL: ' . $target . ' is in maintenance already'
                        . ($current['until'] > 0 ? ' until ' . gmdate('Y-m-d\TH:i:s\Z', $current['until']) : ' (no end)')
                        . '. Disable it first (--disable=' . $target . ').');

                    return 2;
                }
            }
        }

        $base = $startAt > 0 ? $startAt : time();
        $until = $ttl > 0 ? $base + $ttl : 0;

        $failed = 0;
        foreach ($targets as $target) {
            $ok = Maintenance::set($target, $enabled, $message, $ttl, $startAt);
            if (!$ok) {
                $failed++;
            }
            if (!$enabled) {
                self::log(($ok ? 'ok  ' : 'FAIL') . ': ' . $target . ' maintenance=off');
                continue;
            }
            if ($startAt > 0 && $startAt > time()) {
                $detail = ' starts=' . Duration::formatInstant($startAt)
                    . ' (in ' . Duration::format($startAt - time()) . ')'
                    . ($longTerm ? ' until=long-term (no end)' : ' until=' . Duration::formatInstant($until));
                self::log(($ok ? 'scheduled' : 'FAIL') . ': ' . $target . $detail);
                continue;
            }
            $detail = $longTerm || $ttl <= 0
                ? ' until=long-term (no end)'
                : ' until=' . Duration::formatInstant($until) . ' (in ' . Duration::format($ttl) . ')';
            self::log(($ok ? 'ok  ' : 'FAIL') . ': ' . $target . ' maintenance=on' . $detail);
        }

        if (count($targets) > 1) {
            self::log(($failed === 0 ? 'ok' : 'FAIL') . ': ' . count($targets) . ' endpoint(s), ' . $failed . ' failed');
        }

        return $failed === 0 ? 0 : 1;
    }

    /**
     * Resolve a bare `m` from the console: month or minute.
     *
     * The parser refuses to guess; this is the only place that may answer, and it
     * answers from a human. A non-interactive run (piped stdin) can still answer by
     * sending the word, which is what makes the behaviour testable.
     *
     * @param int $count
     * @return string 'mo' or 'min'
     */
    private static function askMinuteOrMonth($count)
    {
        fwrite(STDOUT, $count . "m 有歧义：是「月」还是「分钟」？输入 mo/month/月 或 min/minute/分钟： ");
        $line = fgets(STDIN);
        $answer = strtolower(trim($line === false ? '' : $line));

        if (preg_match('/^(mo|mon|month|月)/u', $answer) === 1) {
            return 'mo';
        }
        if (preg_match('/^(min|minute|分钟|分)/u', $answer) === 1) {
            return 'min';
        }

        return '';
    }

    /**
     * Rebuild the announcement board from content/announcements/*.md.
     *
     * The only supported way to publish: the operator edits a Markdown file, runs
     * this, and the compiled artifact the request path reads is replaced atomically.
     * `--check` validates without writing, which is what a deploy should run first.
     * Everything else (title, date, author, level, lang, refusable, expires) lives in
     * the file's front matter -- there is no second place to keep it in sync.
     *
     * `lang` is printed next to the id because a notice published in two languages is
     * two files with ONE id, and an operator looking at this report needs to see that
     * both variants made it in.
     */
    /**
     * Refresh the daily CDN/node snapshot used by the landing page and status board.
     */
    private static function cdnStats(array $options)
    {
        $snapshot = CdnStats::refresh();
        if (!empty($options['json'])) {
            echo json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            return 0;
        }
        echo 'cdnstats: day=' . $snapshot['day']
            . ' visits=' . (isset($snapshot['today']['visits']) && $snapshot['today']['visits'] !== null ? $snapshot['today']['visits'] : '-')
            . ' cached=' . (int) $snapshot['today']['cached_bytes']
            . ' pow=' . (int) $snapshot['today']['pow']
            . ' forwarding=' . $snapshot['forwarding']['label']
            . "\n";
        foreach ($snapshot['nodes'] as $node) {
            echo '  ' . $node['name'] . ' online=' . ($node['online'] === null ? '?' : ($node['online'] ? 'yes' : 'no'))
                . ' requests=' . ($node['requests'] === null ? '-' : $node['requests'])
                . ' in=' . ($node['in_bytes'] === null ? '-' : $node['in_bytes'])
                . ' out=' . ($node['out_bytes'] === null ? '-' : $node['out_bytes'])
                . ' source=' . $node['source'] . "\n";
        }
        return 0;
    }

    private static function announcements(array $options)
    {
        $check = !empty($options['check']);
        $force = !empty($options['force']);
        $dir = isset($options['source']) && is_string($options['source']) ? (string) $options['source'] : null;
        $report = AnnouncementBoard::compile($dir, $check, null, $force);

        if (!empty($options['json'])) {
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

            return empty($report['errors']) ? 0 : 1;
        }

        self::log($check ? 'announcements: check only, nothing written' : 'announcements: rebuild');
        self::log('  source  ' . $report['source']);
        self::log('  target  ' . $report['target'] . ($report['written'] ? '  (written)' : ''));
        self::log('  files   ' . $report['files'] . '   compiled ' . $report['compiled'] . '   skipped ' . $report['skipped']);

        // Say which ones visitors will actually see, and which are waiting. Without
        // this a scheduled notice looks published because it is in the artifact.
        $live = array();
        foreach (AnnouncementBoard::select($report['items']) as $item) {
            $live[(string) $item['id']] = true;
        }
        $now = time();
        foreach ($report['items'] as $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }
            if (isset($live[(string) $item['id']])) {
                $state = 'live';
            } elseif (!empty($item['starts_at']) && (int) $item['starts_at'] > $now) {
                $state = 'scheduled ' . $item['date'];
            } else {
                $state = 'expired ' . (isset($item['expires']) ? $item['expires'] : '');
            }
            self::log(sprintf(
                '  %-9s %-8s %-10s %s',
                '[' . (isset($item['level']) ? $item['level'] : '?') . ']',
                $state,
                isset($item['date']) ? $item['date'] : '',
                isset($item['title']) ? $item['title'] : ''
            ));
            self::log(sprintf(
                '  %-9s %-8s %-10s %s',
                '',
                '',
                '',
                $item['id'] . '  ' . (isset($item['lang']) ? $item['lang'] : 'all')
                    . (empty($item['refusable']) ? '' : '  (refusable)')
            ));
        }

        foreach ($report['warnings'] as $warning) {
            self::log('  WARN   ' . $warning);
        }
        foreach ($report['errors'] as $error) {
            self::log('  ERROR  ' . $error);
        }

        if (empty($report['errors'])) {
            self::log($check ? 'ok: the board validates' : 'ok: the board is published');
        } else {
            self::log('FAILED: ' . count($report['errors']) . ' error(s), nothing was published');
        }

        return empty($report['errors']) ? 0 : 1;
    }

    /**
     * 重建指示符映射：data/tle-alias.txt → data/tle-alias.json。
     *
     * 这个命令存在的理由只有一条：**冲突要在这里停下来问人，而不是在请求路径上
     * 悄悄决定**。目标编号如果已经是一颗真实卫星，写进去就等于把真记录吞掉；
     * 所以编译时先对着当前目录检查，冲突就逐条提问（或要求 --overwrite / 行内 `!`），
     * 没解决就整批不写。请求路径永远只读已经校验过的产物。
     */
    /**
     * 重建指示符映射：data/*-alias.txt → data/*-alias.json。
     *
     * 这个命令存在的理由只有一条：**冲突要在这里停下来问人，而不是在请求路径上
     * 悄悄决定**。目标编号如果已经是一颗真实卫星，写进去就等于把真记录吞掉；
     * 所以编译时先对着当前目录检查，冲突就逐条提问（或要求 --overwrite / 行内 `!`），
     * 没解决就整批不写。请求路径永远只读已经校验过的产物。
     *
     * --target 决定编译哪几张表：
     *   tle（默认）     轨道信息      data/tle-alias.txt        → data/tle-alias.json
     *   satellites      卫星信息      data/satellite-alias.txt  → data/satellite-alias.json
     *   transmitters    转发器        data/transmitter-alias.txt → data/transmitter-alias.json
     *   all             三张都编译
     */
    private static function alias(array $options)
    {
        $targets = self::aliasTargets($options);
        if ($targets === null) {
            return 2;
        }

        $results = array();
        $failed = false;
        foreach ($targets as $target) {
            $results[$target] = $target === 'tle'
                ? self::compileTleAlias($options)
                : self::compileCatalogAlias($target, $options);
            if (!empty($results[$target]['report']['errors'])) {
                $failed = true;
            }
        }

        if (!empty($options['json'])) {
            $reports = array();
            foreach ($results as $target => $result) {
                $reports[$target] = $result['report'];
            }
            $payload = count($reports) === 1 ? reset($reports) : $reports;
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

            return $failed ? 1 : 0;
        }

        foreach ($results as $target => $result) {
            if ($target === 'tle') {
                self::printTleAlias($result);
            } else {
                self::printCatalogAlias($target, $result);
            }
        }

        return $failed ? 1 : 0;
    }

    /**
     * @return array<int,string>|null null = bad --target (already reported)
     */
    private static function aliasTargets(array $options)
    {
        $known = array('tle', 'satellites', 'transmitters');
        $raw = isset($options['target']) && is_string($options['target']) ? $options['target'] : 'tle';
        $targets = array();
        foreach (explode(',', $raw) as $part) {
            $part = strtolower(trim($part));
            if ($part === '') {
                continue;
            }
            if ($part === 'all') {
                return $known;
            }
            if (!in_array($part, $known, true)) {
                self::log('FAIL: unknown --target "' . $part . '" (tle|satellites|transmitters|all)');

                return null;
            }
            if (!in_array($part, $targets, true)) {
                $targets[] = $part;
            }
        }

        return $targets === array() ? array('tle') : $targets;
    }

    /**
     * @return array{report:array,check:bool,note:string}
     */
    private static function compileTleAlias(array $options)
    {
        $check = !empty($options['check']);
        $overwrite = null;
        if (isset($options['overwrite'])) {
            $overwrite = true;
        } elseif (isset($options['no-overwrite'])) {
            $overwrite = false;
        }
        $source = isset($options['source']) && is_string($options['source']) ? (string) $options['source'] : null;

        // 当前目录：真实存在、且不是镜像出来的编号。缓存冷的时候这一步会去取上游，
        // 那是可以接受的代价——它是运维手动跑的，而且比"猜"便宜得多。
        $catalog = array();
        $catalogNote = '';
        if (empty($options['no-catalog'])) {
            try {
                $merged = Repository::merged();
                foreach ((array) $merged['data'] as $norad => $record) {
                    if (empty($record['alias_of'])) {
                        $catalog[(string) $norad] = (string) $record['name'];
                    }
                }
            } catch (\Throwable $e) {
                $catalogNote = 'catalog unavailable (' . $e->getMessage() . '), conflicts will be resolved at build time';
            }
        } else {
            $catalogNote = '--no-catalog: conflicts cannot be detected here';
        }

        $ask = $overwrite === null && empty($options['yes']) && self::isTty();
        $report = TleAlias::compile($source, $check, $overwrite, $ask, $catalog);

        return array('report' => $report, 'check' => $check, 'note' => $catalogNote);
    }

    /**
     * 卫星信息 / 转发器：目录本身就是解析来源和冲突判据，取不到就没法编译。
     *
     * @return array{report:array,check:bool,note:string}
     */
    private static function compileCatalogAlias($target, array $options)
    {
        $check = !empty($options['check']);
        $overwrite = null;
        if (isset($options['overwrite'])) {
            $overwrite = true;
        } elseif (isset($options['no-overwrite'])) {
            $overwrite = false;
        }
        $source = isset($options['source']) && is_string($options['source']) ? (string) $options['source'] : null;

        $satellites = array();
        $transmitters = array();
        $note = '';
        try {
            $sats = Repository::dataset('satnogs_satellites');
            $satellites = isset($sats['data']) && is_array($sats['data']) ? $sats['data'] : array();
            if ($target === 'transmitters') {
                $trans = Repository::dataset('satnogs_transmitters');
                $transmitters = isset($trans['data']) && is_array($trans['data']) ? $trans['data'] : array();
            }
        } catch (\Throwable $e) {
            $note = 'catalog unavailable (' . $e->getMessage() . ')';
        }

        if ($satellites === array()) {
            $report = array(
                'target'    => $target,
                'source'    => CatalogAlias::sourceFile($target),
                'artifact'  => CatalogAlias::compiledFile($target),
                'lines'     => 0,
                'entries'   => 0,
                'conflicts' => array(),
                'errors'    => array('the satellites catalogue is unavailable, so sources cannot be resolved; nothing was written'),
                'warnings'  => array(),
                'items'     => array(),
                'written'   => false,
            );

            return array('report' => $report, 'check' => $check, 'note' => $note);
        }

        $ask = $overwrite === null && empty($options['yes']) && self::isTty();
        $report = CatalogAlias::compile($target, $satellites, $transmitters, $source, $check, $overwrite, $ask);

        return array('report' => $report, 'check' => $check, 'note' => $note);
    }

    private static function printTleAlias(array $result)
    {
        $report = $result['report'];
        $check = $result['check'];
        $catalogNote = $result['note'];

        self::log($check ? 'alias: tle, check only, nothing written' : 'alias: tle rebuild');
        self::log('  source  ' . $report['source']);
        self::log('  target  ' . $report['target'] . ($report['written'] ? '  (written)' : ''));
        self::log('  lines   ' . $report['lines'] . '   entries ' . $report['entries']);
        if ($catalogNote !== '') {
            self::log('  WARN    ' . $catalogNote);
        }

        foreach ($report['items'] as $item) {
            $from = $item['norad'] !== '' ? $item['norad'] : $item['name'];
            self::log(sprintf(
                '  %-9s %-10s <- %-10s %s',
                '[ok]',
                $item['target'],
                $from,
                ($item['name'] !== '' && $item['norad'] !== '' ? $item['name'] . '  ' : '')
                . 'line ' . $item['line']
                . (empty($item['overwrite']) ? '' : '  (may overwrite)')
            ));
        }

        foreach ($report['warnings'] as $warning) {
            self::log('  WARN    ' . $warning);
        }
        foreach ($report['errors'] as $error) {
            self::log('  ERROR   ' . $error);
        }

        if (!empty($report['errors'])) {
            self::log('FAILED: ' . count($report['errors']) . ' error(s), nothing was written');

            return;
        }

        self::log($check
            ? 'ok: the mapping validates (' . $report['entries'] . ' entries)'
            : 'ok: ' . $report['entries'] . ' entries published; run `php index.php refresh --target=tle` to apply them now');
    }

    private static function printCatalogAlias($target, array $result)
    {
        $report = $result['report'];
        $check = $result['check'];

        self::log($check ? 'alias: ' . $target . ', check only, nothing written' : 'alias: ' . $target . ' rebuild');
        self::log('  source  ' . $report['source']);
        self::log('  target  ' . $report['artifact'] . ($report['written'] ? '  (written)' : ''));
        self::log('  lines   ' . $report['lines'] . '   entries ' . $report['entries']);
        if ($result['note'] !== '') {
            self::log('  WARN    ' . $result['note']);
        }

        foreach ($report['items'] as $item) {
            if ($item['kind'] === 'uuid') {
                $from = '@' . $item['uuid'];
            } elseif ($item['source_norad'] !== '') {
                $from = $item['source_norad'];
            } elseif ($item['norad'] !== '') {
                $from = $item['norad'];
            } elseif ($item['sat_id'] !== '') {
                $from = $item['sat_id'];
            } else {
                $from = $item['name'];
            }
            self::log(sprintf(
                '  %-9s %-10s <- %-24s %s',
                '[ok]',
                $item['target'],
                $from,
                ($item['name'] !== '' ? $item['name'] . '  ' : '')
                . 'line ' . $item['line']
                . (empty($item['overwrite']) ? '' : '  (may overwrite)')
            ));
        }

        foreach ($report['warnings'] as $warning) {
            self::log('  WARN    ' . $warning);
        }
        foreach ($report['errors'] as $error) {
            self::log('  ERROR   ' . $error);
        }

        if (!empty($report['errors'])) {
            self::log('FAILED: ' . count($report['errors']) . ' error(s), nothing was written');

            return;
        }

        self::log($check
            ? 'ok: the mapping validates (' . $report['entries'] . ' entries)'
            : 'ok: ' . $report['entries'] . ' entries published; applies from the next request (no cache rebuild needed)');
    }

    private static function autoRoute(array $options)
    {
        $report = AutoRoute::run();
        foreach ($report['probes'] as $host => $probe) {
            self::log(sprintf(
                '  %-30s %-4s %5dms %s',
                $host,
                !empty($probe['ok']) ? 'ok' : 'FAIL',
                (int) $probe['ms'],
                !empty($probe['error']) ? $probe['error'] : ('HTTP ' . (int) $probe['code'])
            ));
        }
        self::log('route: ' . ($report['best'] !== '' ? $report['best'] : 'origin (no CDN node answered)'));

        return $report['best'] !== '' ? 0 : 1;
    }

    private static function isTty()
    {
        if (function_exists('stream_isatty') && defined('STDIN')) {
            return (bool) @stream_isatty(STDIN);
        }

        return false;
    }

    private static function help()
    {
        self::log((string) Config::get('service.name', 'API') . ' CLI v' . (string) Config::get('service.version', ''));
        self::log('  php index.php refresh [--target=tle,satellites,...|all] [--json]');
        self::log('  php index.php reload  [--target=all|tle|weather|...] [--json]   (ignore TTL, overwrite)');
        self::log('  php index.php health [--json]');
        self::log('  php index.php prune');
        self::log('  php index.php route                 probes the CDN nodes and publishes the fastest for nginx API routing');
        self::log('  php index.php maintenance --enable=<endpoint>|--disable=<endpoint|all> [--message=...] [--ttl=3600]');
        self::log('  php index.php announcements [--check] [--force] [--source=dir] [--json]');
        self::log('     publishes content/announcements/*.md as the site announcement board');
        self::log('  php index.php alias [--target=tle|satellites|transmitters|all] [--check] [--overwrite|--no-overwrite] [--json]');
        self::log('     compiles data/tle-alias.txt         into data/tle-alias.json         (orbit mirrors)');
        self::log('              data/satellite-alias.txt   into data/satellite-alias.json   (satellite-info mirrors)');
        self::log('              data/transmitter-alias.txt into data/transmitter-alias.json (transmitter mirrors)');
        self::log('cache backend: ' . Store::backendName());

        return 0;
    }

    private static function log($line)
    {
        $text = '[' . gmdate('H:i:s') . '] ' . $line . "\n";
        // STDOUT is not defined in every CLI-ish SAPI (e.g. the embedded one).
        if (defined('STDOUT')) {
            fwrite(STDOUT, $text);

            return;
        }
        echo $text;
    }
}
