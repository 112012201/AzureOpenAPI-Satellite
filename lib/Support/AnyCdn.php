<?php

namespace SatApi\Support;

use SatApi\Config;

/**
 * AnyCDN (scdn.io / CDNFly panel) statistics adapter.
 *
 * The public site does not publish an API reference, but the panel exposes the
 * CDNFly v1 endpoints documented at doc.cdnfly.com:
 *   GET /v1/monitor/site/realtime?type=req|traffic|backend-traffic
 *       &domain=<host>&start=YYYY-MM-DD HH:MM:SS&end=YYYY-MM-DD HH:MM:SS
 * Authentication is the panel's account-level API key: headers `api-key` and
 * `api-secret` (Account center → API key).
 *
 * Credentials are read from conf/cdn.php's `anycdn` block or SCDN_API_* env
 * variables and are never logged or returned.
 */
final class AnyCdn
{
    /** @var array<string,string>|null */
    private static $config = null;

    /** @return array<string,string> */
    public static function config()
    {
        if (self::$config !== null) {
            return self::$config;
        }
        $out = array(
            'endpoint'   => 'https://user.cdn1.vip',
            'api_key'    => '',
            'api_secret' => '',
            'domain'     => 'satellite.db.authskin.xyz',
        );
        $file = Config::path('conf/cdn.php');
        if (is_file($file)) {
            $data = @include $file;
            if (is_array($data) && isset($data['anycdn']) && is_array($data['anycdn'])) {
                foreach (array_keys($out) as $key) {
                    if (isset($data['anycdn'][$key]) && is_string($data['anycdn'][$key])) {
                        $out[$key] = trim($data['anycdn'][$key]);
                    }
                }
            }
        }
        $env = array(
            'endpoint'   => array('SCDN_API_URL', 'ANYCDN_API_URL'),
            'api_key'    => array('SCDN_API_KEY', 'ANYCDN_API_KEY'),
            'api_secret' => array('SCDN_API_SECRET', 'ANYCDN_API_SECRET'),
            'domain'     => array('SCDN_DOMAIN', 'ANYCDN_DOMAIN'),
        );
        foreach ($env as $key => $names) {
            if ($out[$key] !== '') {
                continue;
            }
            foreach ($names as $name) {
                $value = getenv($name);
                if (is_string($value) && trim($value) !== '') {
                    $out[$key] = trim($value);
                    break;
                }
            }
        }
        if ($out['endpoint'] === '') {
            $out['endpoint'] = 'https://user.cdn1.vip';
        }
        self::$config = $out;

        return $out;
    }

    public static function configured()
    {
        $c = self::config();
        return $c['api_key'] !== '' && $c['api_secret'] !== '' && $c['domain'] !== '';
    }

    /**
     * GET one panel endpoint and return its `data` payload.
     *
     * @param array<string,string> $params
     * @return mixed
     * @throws \RuntimeException
     */
    private static function get($path, array $params)
    {
        $c = self::config();
        if ($c['api_key'] === '' || $c['api_secret'] === '') {
            throw new \RuntimeException('AnyCDN API key is not configured');
        }
        $url = rtrim($c['endpoint'], '/') . $path . '?' . http_build_query($params);
        $headers = array(
            'api-key: ' . $c['api_key'],
            'api-secret: ' . $c['api_secret'],
            'Accept: application/json',
        );
        $raw = null;
        $status = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                throw new \RuntimeException('AnyCDN transport error: ' . ($err !== '' ? $err : 'no response'));
            }
        } else {
            $context = stream_context_create(array('http' => array(
                'header' => implode("\r\n", $headers),
                'timeout' => 12,
                'ignore_errors' => true,
            )));
            $raw = @file_get_contents($url, false, $context);
            if ($raw === false) {
                throw new \RuntimeException('AnyCDN transport error');
            }
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
                $status = (int) $m[1];
            }
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('AnyCDN returned an invalid response (HTTP ' . $status . ')');
        }
        if (isset($decoded['code']) && (string) $decoded['code'] !== '0') {
            $msg = isset($decoded['msg']) ? (string) $decoded['msg'] : '';
            throw new \RuntimeException('AnyCDN API error: ' . (string) $decoded['code'] . ($msg !== '' ? ' - ' . $msg : ''));
        }
        if ($status >= 400) {
            throw new \RuntimeException('AnyCDN returned HTTP ' . $status);
        }

        return isset($decoded['data']) ? $decoded['data'] : null;
    }

    /** Sum either [timestamp, value] pairs or {date, value} objects. */
    public static function sumSeries($data)
    {
        if (!is_array($data)) {
            return null;
        }
        $sum = 0.0;
        $found = false;
        foreach ($data as $point) {
            if (is_array($point)) {
                if (isset($point['value']) && is_numeric($point['value'])) {
                    $sum += (float) $point['value'];
                    $found = true;
                } elseif (isset($point[1]) && is_numeric($point[1])) {
                    $sum += (float) $point[1];
                    $found = true;
                } elseif (isset($point['data']) && is_array($point['data'])) {
                    $nested = self::sumSeries($point['data']);
                    if ($nested !== null) {
                        $sum += $nested;
                        $found = true;
                    }
                }
            } elseif (is_numeric($point)) {
                $sum += (float) $point;
                $found = true;
            }
        }

        return $found ? (int) round($sum) : null;
    }

    /**
     * @return array{requests:?int,in_bytes:?int,out_bytes:?int,notes:array<int,string>}
     */
    public static function fetch($start, $end)
    {
        $out = array('requests' => null, 'in_bytes' => null, 'out_bytes' => null, 'notes' => array());
        $c = self::config();
        $params = array(
            'domain' => $c['domain'],
            'start'  => $start->format('Y-m-d H:i:s'),
            'end'    => $end->format('Y-m-d H:i:s'),
        );
        $metrics = array(
            'requests' => 'req',
            'out_bytes' => 'traffic',
            'in_bytes' => 'backend-traffic',
        );
        foreach ($metrics as $key => $type) {
            try {
                $data = self::get('/v1/monitor/site/realtime', $params + array('type' => $type));
                $out[$key] = self::sumSeries($data);
            } catch (\RuntimeException $e) {
                $out['notes'][] = 'anycdn-' . $type . ': ' . $e->getMessage();
            }
        }

        return $out;
    }
}
