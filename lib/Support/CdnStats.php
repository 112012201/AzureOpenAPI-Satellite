<?php

namespace SatApi\Support;

use SatApi\Config;

/**
 * Daily site statistics and per-node forwarding picture.
 *
 * Sources, in order:
 *   - EdgeOne  (Tencent Cloud TEO): DescribeTimingL7AnalysisData + OriginPullData
 *   - Tencent Cloud CDN: DescribeCdnData + DescribeOriginData
 *   - AnyCDN: not configured yet (shows the probe state and "—" for traffic)
 *   - origin: the nginx satapi-traffic log (host, request_length, bytes_sent)
 *   - local: cached dataset bytes modified today, PoW successes today
 *
 * `refresh()` is run from the CLI (and a cron entry) into data/state/cdn-stats.json.
 * Pages only read that file, so a slow or failing CDN API never blocks a request.
 * Credentials live in conf/cdn.php (0600) or TENCENTCLOUD_* env variables; the
 * snapshot contains only public numbers and sanitized status strings.
 */
final class CdnStats
{
    const TZ = 'Asia/Shanghai';
    const EXTERNAL_ORIGIN_MAX_AGE = 900;

    /**
     * Nodes shown on the landing page / status board. Includes the direct origin
     * (measured for display and comparison, never offered as a switch target by
     * assets/nodes.js because its cdn is "none").
     *
     * @return array<int,array<string,string>>
     */
    public static function bootNodes()
    {
        $names = array(
            'primary' => 'EdgeOne',
            'scdn'    => 'AnyCDN',
            'tencent' => 'Tencent CDN',
            'origin'  => 'Origin',
        );
        $out = array();
        foreach (Config::endpoints() as $id => $entry) {
            $host = trim((string) (isset($entry['host']) ? $entry['host'] : ''));
            $url = trim((string) (isset($entry['url']) ? $entry['url'] : ''));
            if ($host === '' || $url === '') {
                continue;
            }
            $out[] = array(
                'id'   => (string) $id,
                'name' => isset($names[$id]) ? $names[$id] : (string) $id,
                'host'   => $host,
                'url'    => rtrim($url, '/'),
                'target' => rtrim(trim((string) (isset($entry['target']) ? $entry['target'] : '')), '/'),
                'cdn'    => strtolower(trim((string) (isset($entry['cdn']) ? $entry['cdn'] : ''))),
            );
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public static function dayInfo($now = null)
    {
        $tz = new \DateTimeZone(self::TZ);
        $moment = $now !== null
            ? (new \DateTimeImmutable('@' . (int) $now))->setTimezone($tz)
            : new \DateTimeImmutable('now', $tz);
        $start = $moment->setTime(0, 0, 0);
        $end = $moment;

        return array(
            'day'   => $moment->format('Y-m-d'),
            'start' => $start,
            'end'   => $end,
        );
    }

    private static function snapshotFile()
    {
        return (string) Config::get('stats.cdn_file', Config::path('data/state/cdn-stats.json'));
    }

    private static function todayFile()
    {
        return (string) Config::get('stats.today_file', Config::path('data/state/site-today.json'));
    }

    private static function trafficLog()
    {
        return (string) Config::get('stats.traffic_log', '/www/wwwlogs/satapi-traffic.log');
    }

    private static function forwardingFile()
    {
        return (string) Config::get('stats.forwarding_file', Config::path('data/state/forwarding.json'));
    }

    private static function cdnConfig()
    {
        $file = Config::path('conf/cdn.php');
        if (!is_file($file)) {
            return array();
        }
        $data = @include $file;

        return is_array($data) ? $data : array();
    }

    /** @return array<string,string> */
    private static function tencentOptions()
    {
        $all = self::cdnConfig();
        $t = (isset($all['tencentcloud']) && is_array($all['tencentcloud']))
            ? $all['tencentcloud']
            : $all;

        return array(
            'edgeone_zone_id' => isset($t['edgeone_zone_id']) ? trim((string) $t['edgeone_zone_id']) : '',
            'edgeone_domain'  => isset($t['edgeone_domain']) && $t['edgeone_domain'] !== ''
                ? trim((string) $t['edgeone_domain'])
                : 'satellite.api.authskin.xyz',
            'cdn_domain'      => isset($t['cdn_domain']) && $t['cdn_domain'] !== ''
                ? trim((string) $t['cdn_domain'])
                : 'satellite.cdn.authskin.xyz',
        );
    }

    /** Increment today's successful proof-of-work verification counter. */
    public static function recordPow()
    {
        $path = self::todayFile();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $day = self::dayInfo()['day'];
        $fh = @fopen($path, 'c+');
        if (!$fh) {
            return;
        }
        if (flock($fh, LOCK_EX)) {
            rewind($fh);
            $raw = stream_get_contents($fh);
            $data = json_decode((string) $raw, true);
            if (!is_array($data) || (isset($data['day']) ? $data['day'] : '') !== $day) {
                $data = array('day' => $day, 'pow' => 0);
            }
            $data['pow'] = (int) (isset($data['pow']) ? $data['pow'] : 0) + 1;
            $data['updated_at'] = time();
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, json_encode($data, JSON_UNESCAPED_SLASHES));
            fflush($fh);
            flock($fh, LOCK_UN);
        }
        fclose($fh);
    }

    public static function powToday($day = null)
    {
        $day = $day !== null ? (string) $day : self::dayInfo()['day'];
        $raw = @file_get_contents(self::todayFile());
        if (!is_string($raw) || $raw === '') {
            return 0;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || (isset($data['day']) ? $data['day'] : '') !== $day) {
            return 0;
        }

        return max(0, (int) (isset($data['pow']) ? $data['pow'] : 0));
    }

    /** Bytes of dataset cache files written today (Asia/Shanghai). */
    public static function cachedTodayBytes($day = null)
    {
        $day = $day !== null ? (string) $day : self::dayInfo()['day'];
        $tz = new \DateTimeZone(self::TZ);
        $files = glob(Config::path('data/cache/*.cache')) ?: array();
        $files[] = Config::path('data/state/spacetrack.gp.json');
        $total = 0;
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mtime = @filemtime($file);
            if ($mtime === false) {
                continue;
            }
            $fileDay = (new \DateTimeImmutable('@' . $mtime))->setTimezone($tz)->format('Y-m-d');
            if ($fileDay === $day) {
                $total += max(0, (int) @filesize($file));
            }
        }

        return $total;
    }

    /**
     * Parse the nginx stats log (one line: time_iso8601|host|method|uri|status|
     * request_length|bytes_sent). Only the direct origin host contributes to the
     * origin node, so CDN back-to-origin rows are not counted twice.
     *
     * @return array<string,mixed>
     */
    public static function parseTrafficLog($path = null, $day = null)
    {
        $path = $path !== null ? (string) $path : self::trafficLog();
        $day = $day !== null ? (string) $day : self::dayInfo()['day'];
        $originHost = 'satellite.authskin.xyz';
        $out = array(
            'available' => false,
            'file'      => $path,
            'requests'  => 0,
            'in_bytes'  => 0,
            'out_bytes' => 0,
            'rows'      => 0,
        );
        if (!is_file($path) || !is_readable($path)) {
            return $out;
        }
        $out['available'] = true;
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            $out['available'] = false;
            return $out;
        }
        while (($line = fgets($fh)) !== false) {
            $parts = explode('|', trim($line), 7);
            if (count($parts) < 7) {
                continue;
            }
            if (substr($parts[0], 0, 10) !== $day) {
                continue;
            }
            $out['rows']++;
            if (strtolower($parts[1]) !== $originHost) {
                continue;
            }
            $out['requests']++;
            $out['in_bytes'] += max(0, (int) $parts[5]);
            $out['out_bytes'] += max(0, (int) $parts[6]);
        }
        fclose($fh);

        return $out;
    }

    /** @return array<string,mixed> */
    private static function localToday($day)
    {
        $log = self::parseTrafficLog(null, $day);

        return array(
            'day'          => $day,
            'cached_bytes' => self::cachedTodayBytes($day),
            'pow'          => self::powToday($day),
            'origin_log'   => $log,
        );
    }

    /** @return array<string,mixed>|null */
    private static function readExternalForwarding()
    {
        $file = self::forwardingFile();
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return null;
        }
        $origin = isset($data['origin']) ? strtolower(trim((string) $data['origin'])) : '';
        if ($origin !== 'up' && $origin !== 'down') {
            return null;
        }
        $checked = isset($data['checked_at']) ? (int) $data['checked_at'] : 0;
        if ($checked <= 0) {
            $checked = (int) @filemtime($file);
        }
        if ($checked <= 0 || (time() - $checked) > self::EXTERNAL_ORIGIN_MAX_AGE) {
            return null;
        }

        return $data;
    }

    private static function probeUrl($url)
    {
        $target = rtrim((string) $url, '/') . '/v1/health/live';
        if (function_exists('curl_init')) {
            $ch = curl_init($target);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_NOBODY, false);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return $body !== false && $status >= 200 && $status < 400;
        }
        $context = stream_context_create(array('http' => array('timeout' => 5, 'ignore_errors' => true)));
        $body = @file_get_contents($target, false, $context);
        if ($body === false) {
            return false;
        }
        if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
            return ((int) $m[1]) >= 200 && ((int) $m[1]) < 400;
        }

        return false;
    }

    /**
     * Sum one metric from an EdgeOne TimingDataRecord response.
     *
     * @param array $response
     * @param string $listKey 'Data' or 'TimingDataRecords'
     * @param string $metric
     * @return int|null
     */
    public static function timingSum(array $response, $listKey, $metric)
    {
        $records = isset($response[$listKey]) && is_array($response[$listKey]) ? $response[$listKey] : array();
        $found = false;
        $sum = 0.0;
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            foreach (array('TypeValue', 'FloatTypeValue') as $field) {
                $list = isset($record[$field]) && is_array($record[$field]) ? $record[$field] : array();
                foreach ($list as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $name = isset($item['MetricName']) ? (string) $item['MetricName'] : '';
                    if ($name !== '' && $name !== $metric) {
                        continue;
                    }
                    $found = true;
                    if (isset($item['Sum']) && is_numeric($item['Sum'])) {
                        $sum += (float) $item['Sum'];
                    } elseif (isset($item['Value']) && is_numeric($item['Value'])) {
                        $sum += (float) $item['Value'];
                    } elseif (isset($item['Detail']) && is_array($item['Detail'])) {
                        foreach ($item['Detail'] as $point) {
                            if (is_array($point) && isset($point['Value']) && is_numeric($point['Value'])) {
                                $sum += (float) $point['Value'];
                            }
                        }
                    }
                }
            }
        }

        return $found ? (int) round($sum) : null;
    }

    /** @return int|null */
    private static function cdnMetric(array $response, $key, $metric)
    {
        $resources = isset($response['Data']) && is_array($response['Data']) ? $response['Data'] : array();
        $found = false;
        $sum = 0.0;
        foreach ($resources as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            $items = isset($resource[$key]) && is_array($resource[$key]) ? $resource[$key] : array();
            foreach ($items as $item) {
                if (!is_array($item) || (isset($item['Metric']) ? (string) $item['Metric'] : '') !== $metric) {
                    continue;
                }
                $found = true;
                if (isset($item['SummarizedData']['Value']) && is_numeric($item['SummarizedData']['Value'])) {
                    $sum += (float) $item['SummarizedData']['Value'];
                } elseif (isset($item['DetailData']) && is_array($item['DetailData'])) {
                    foreach ($item['DetailData'] as $point) {
                        if (is_array($point) && isset($point['Value']) && is_numeric($point['Value'])) {
                            $sum += (float) $point['Value'];
                        }
                    }
                }
            }
        }

        return $found ? (int) round($sum) : null;
    }

    /** @return array{requests:?int,in_bytes:?int,out_bytes:?int,notes:array<int,string>} */
    private static function fetchEdgeOne($start, $end)
    {
        $out = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'notes' => array());
        $opts = self::tencentOptions();
        $zone = $opts['edgeone_zone_id'] !== '' ? $opts['edgeone_zone_id'] : '*';
        $base = array(
            'StartTime' => $start->format('c'),
            'EndTime'   => $end->format('c'),
            'Interval'  => 'hour',
            'ZoneIds'   => array($zone),
            // Restrict the zone aggregate to this site's hostname; the zone also
            // carries docs.authskin.xyz and a preview host.
            'Filters'   => array(array(
                'Key'      => 'domain',
                'Operator' => 'equals',
                'Value'    => array($opts['edgeone_domain']),
            )),
        );
        try {
            $l7 = TencentCloud::call('teo', 'DescribeTimingL7AnalysisData', '2022-09-01', $base + array(
                'MetricNames' => array('l7Flow_request', 'l7Flow_outFlux'),
            ));
            $out['requests'] = self::timingSum($l7, 'Data', 'l7Flow_request');
            $out['out_bytes'] = self::timingSum($l7, 'Data', 'l7Flow_outFlux');
        } catch (\RuntimeException $e) {
            $out['notes'][] = 'edgeone-l7: ' . $e->getMessage();
        }
        try {
            $pull = TencentCloud::call('teo', 'DescribeTimingL7OriginPullData', '2022-09-01', $base + array(
                'MetricNames' => array('l7Flow_inFlux_hy'),
            ));
            $out['in_bytes'] = self::timingSum($pull, 'TimingDataRecords', 'l7Flow_inFlux_hy');
        } catch (\RuntimeException $e) {
            $out['notes'][] = 'edgeone-origin: ' . $e->getMessage();
        }

        return $out;
    }

    /** @return array{requests:?int,in_bytes:?int,out_bytes:?int,notes:array<int,string>} */
    private static function fetchTencentCdn($start, $end)
    {
        $out = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'notes' => array());
        $opts = self::tencentOptions();
        $base = array(
            'StartTime' => $start->format('Y-m-d H:i:s'),
            'EndTime'   => $end->format('Y-m-d H:i:s'),
            'Interval'  => 'hour',
            'Area'      => 'overseas',
            'Domains'   => array($opts['cdn_domain']),
        );
        try {
            $requests = TencentCloud::call('cdn', 'DescribeCdnData', '2018-06-06', $base + array('Metric' => 'request'));
            $out['requests'] = self::cdnMetric($requests, 'CdnData', 'request');
            $flux = TencentCloud::call('cdn', 'DescribeCdnData', '2018-06-06', $base + array('Metric' => 'flux'));
            $out['out_bytes'] = self::cdnMetric($flux, 'CdnData', 'flux');
        } catch (\RuntimeException $e) {
            $out['notes'][] = 'tencent-cdn: ' . $e->getMessage();
        }
        try {
            $origin = TencentCloud::call('cdn', 'DescribeOriginData', '2018-06-06', $base + array('Metric' => 'flux'));
            $out['in_bytes'] = self::cdnMetric($origin, 'OriginData', 'flux');
        } catch (\RuntimeException $e) {
            $out['notes'][] = 'tencent-origin: ' . $e->getMessage();
        }

        return $out;
    }

    /**
     * Rebuild the cached snapshot. Called from CLI/cron, never from a page request.
     *
     * @return array<string,mixed>
     */
    public static function refresh()
    {
        $info = self::dayInfo();
        $day = $info['day'];
        $start = $info['start'];
        $end = $info['end'];
        $local = self::localToday($day);
        $nodes = self::bootNodes();
        $credOk = TencentCloud::configured();
        $notes = array();
        $statsById = array();

        $online = array();
        foreach ($nodes as $node) {
            if ($node['id'] === 'origin') {
                $online[$node['id']] = true;
            } else {
                $online[$node['id']] = self::probeUrl($node['url']);
            }
        }

        $edge = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'notes' => array());
        $tencent = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'notes' => array());
        $any = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'notes' => array());
        if ($credOk) {
            $edge = self::fetchEdgeOne($start, $end);
            $tencent = self::fetchTencentCdn($start, $end);
            $notes = array_merge($notes, $edge['notes'], $tencent['notes']);
        } else {
            $notes[] = 'cdn-api: conf/cdn.php not configured';
        }
        $anyOk = AnyCdn::configured();
        if ($anyOk) {
            $any = AnyCdn::fetch($start, $end);
            $notes = array_merge($notes, $any['notes']);
        }
        $statsById['primary'] = array(
            'requests' => $edge['requests'], 'in_bytes' => $edge['in_bytes'], 'out_bytes' => $edge['out_bytes'],
            'source' => $credOk ? 'tencentcloud' : 'unconfigured',
        );
        $statsById['tencent'] = array(
            'requests' => $tencent['requests'], 'in_bytes' => $tencent['in_bytes'], 'out_bytes' => $tencent['out_bytes'],
            'source' => $credOk ? 'tencentcloud' : 'unconfigured',
        );
        $statsById['scdn'] = array(
            'requests' => $any['requests'], 'in_bytes' => $any['in_bytes'], 'out_bytes' => $any['out_bytes'],
            'source' => $anyOk ? 'anycdn' : 'unconfigured',
        );
        $statsById['origin'] = array(
            'requests' => $local['origin_log']['available'] ? (int) $local['origin_log']['requests'] : null,
            'in_bytes' => $local['origin_log']['available'] ? (int) $local['origin_log']['in_bytes'] : null,
            'out_bytes' => $local['origin_log']['available'] ? (int) $local['origin_log']['out_bytes'] : null,
            'source' => $local['origin_log']['available'] ? 'nginx' : 'unavailable',
        );

        $nodeRows = array();
        $total = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null);
        $visits = 0;
        $inTotal = 0;
        $outTotal = 0;
        $hasRequests = false;
        foreach ($nodes as $node) {
            $id = $node['id'];
            $stat = isset($statsById[$id]) ? $statsById[$id] : array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'source' => 'unconfigured');
            $nodeRows[] = array(
                'id'       => $id,
                'name'     => $node['name'],
                'host'     => $node['host'],
                'cdn'      => $node['cdn'],
                'online'   => array_key_exists($id, $online) ? $online[$id] : null,
                'requests' => $stat['requests'],
                'in_bytes' => $stat['in_bytes'],
                'out_bytes'=> $stat['out_bytes'],
                'source'   => $stat['source'],
            );
            if ($stat['requests'] !== null) { $visits += (int) $stat['requests']; $hasRequests = true; }
            if ($stat['in_bytes'] !== null) { $inTotal += (int) $stat['in_bytes']; }
            if ($stat['out_bytes'] !== null) { $outTotal += (int) $stat['out_bytes']; }
        }

        $ext = self::readExternalForwarding();
        $originDown = is_array($ext) && isset($ext['origin']) && (string) $ext['origin'] === 'down';
        $downCdn = array();
        foreach ($nodeRows as $row) {
            if ($row['cdn'] !== 'none' && $row['online'] === false) {
                $downCdn[] = $row['name'];
            }
        }
        if ($originDown) {
            $mode = 'detach';
            $label = 'Detach forwarding';
        } elseif ($downCdn !== array()) {
            $mode = 'downgrade';
            $label = 'Downgrade forwarding';
        } else {
            $mode = 'normal';
            $label = 'Normal forwarding';
        }

        $snapshot = array(
            'generated_at' => time(),
            'day'          => $day,
            'today'        => array(
                'visits'       => $hasRequests ? $visits : null,
                'cached_bytes' => (int) $local['cached_bytes'],
                'pow'          => (int) $local['pow'],
                'in_bytes'     => ($inTotal > 0 || self::anySource($nodeRows)) ? $inTotal : null,
                'out_bytes'    => ($outTotal > 0 || self::anySource($nodeRows)) ? $outTotal : null,
            ),
            'forwarding'   => array(
                'mode'       => $mode,
                'label'      => $label,
                'origin'     => $originDown ? 'down' : 'up',
                'down_nodes' => $downCdn,
                'checked_at' => time(),
            ),
            'nodes'        => $nodeRows,
            'total'        => array('in_bytes' => $inTotal, 'out_bytes' => $outTotal),
            'sources'      => array(
                'cdn_api'      => $credOk,
                'anycdn'       => $anyOk ? 'configured' : 'unconfigured',
                'origin_log'   => (bool) $local['origin_log']['available'],
                'forwarding'   => is_array($ext) ? 'external' : 'default',
            ),
            'notes'        => $notes,
        );

        self::writeSnapshot($snapshot);

        return $snapshot;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function anySource(array $rows)
    {
        foreach ($rows as $row) {
            if (isset($row['source']) && $row['source'] !== 'unconfigured' && $row['source'] !== 'unavailable') {
                return true;
            }
        }

        return false;
    }

    private static function writeSnapshot(array $snapshot)
    {
        $file = self::snapshotFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }

    /**
     * Snapshot for page rendering. Reads the cached JSON; if it is missing or from
     * another day, returns a local-only fallback (no network, no API calls).
     *
     * @return array<string,mixed>
     */
    public static function snapshot()
    {
        $info = self::dayInfo();
        $day = $info['day'];
        $raw = @file_get_contents(self::snapshotFile());
        $snapshot = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($snapshot) && (isset($snapshot['day']) ? (string) $snapshot['day'] : '') === $day) {
            $snapshot['max_age'] = (int) Config::get('stats.max_age', 900);
            $snapshot['stale'] = (time() - (int) (isset($snapshot['generated_at']) ? $snapshot['generated_at'] : 0)) > $snapshot['max_age'];

            return $snapshot;
        }

        return self::fallbackSnapshot($day, $info['start']);
    }

    /** @return array<string,mixed> */
    public static function fallbackSnapshot($day = null, $start = null)
    {
        if ($day === null) {
            $info = self::dayInfo();
            $day = $info['day'];
            $start = $info['start'];
        }
        $local = self::localToday($day);
        $nodes = self::bootNodes();
        $rows = array();
        $in = 0;
        $out = 0;
        $origin = null;
        foreach ($nodes as $node) {
            $isOrigin = $node['id'] === 'origin';
            $stat = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'source' => 'unconfigured');
            if ($isOrigin) {
                $stat = array(
                    'requests' => $local['origin_log']['available'] ? (int) $local['origin_log']['requests'] : null,
                    'in_bytes' => $local['origin_log']['available'] ? (int) $local['origin_log']['in_bytes'] : null,
                    'out_bytes' => $local['origin_log']['available'] ? (int) $local['origin_log']['out_bytes'] : null,
                    'source' => $local['origin_log']['available'] ? 'nginx' : 'unavailable',
                );
                $origin = $stat;
            }
            $rows[] = array(
                'id' => $node['id'],
                'name' => $node['name'],
                'host' => $node['host'],
                'cdn' => $node['cdn'],
                'online' => $isOrigin ? true : null,
                'requests' => $stat['requests'],
                'in_bytes' => $stat['in_bytes'],
                'out_bytes' => $stat['out_bytes'],
                'source' => $stat['source'],
            );
            if ($stat['in_bytes'] !== null) { $in += (int) $stat['in_bytes']; }
            if ($stat['out_bytes'] !== null) { $out += (int) $stat['out_bytes']; }
        }

        return array(
            'generated_at' => time(),
            'day' => $day,
            'today' => array(
                'visits' => ($origin !== null && $origin['requests'] !== null) ? (int) $origin['requests'] : null,
                'cached_bytes' => (int) $local['cached_bytes'],
                'pow' => (int) $local['pow'],
                'in_bytes' => $in,
                'out_bytes' => $out,
            ),
            'forwarding' => array(
                'mode' => 'unknown',
                'label' => '—',
                'origin' => 'up',
                'down_nodes' => array(),
                'checked_at' => 0,
            ),
            'nodes' => $rows,
            'total' => array('in_bytes' => $in, 'out_bytes' => $out),
            'sources' => array(
                'cdn_api' => false,
                'anycdn' => 'unconfigured',
                'origin_log' => (bool) $local['origin_log']['available'],
                'forwarding' => 'default',
            ),
            'notes' => array('cdn-stats.json missing or stale; local fallback'),
            'stale' => true,
            'max_age' => (int) Config::get('stats.max_age', 900),
        );
    }
}
