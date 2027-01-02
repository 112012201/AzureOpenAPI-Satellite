<?php

namespace SatApi\Http;

use SatApi\Config;
use SatApi\Logger;

/**
 * Upstream HTTP client.
 *
 * Compared with the previous hand-rolled cURL calls it adds:
 *   - TLS verification that is ON by default (the old code disabled it),
 *   - bounded response size, protocol whitelist and redirect cap,
 *   - transient-failure retries with backoff,
 *   - real timings for the /v1/health + /v1/meta diagnostics,
 *   - a parallel (curl_multi) mode used by the merged TLE endpoint.
 */
final class Client
{
    /** Hosts whose public data may be fetched over plain HTTP when TLS fails. */
    const INSECURE_FALLBACK_HOSTS = array('celestrak.org', 'amsat.org', 'satnogs.org');

    /**
     * https:// URL -> http:// URL, or null when it is not https.
     *
     * @param string $url
     * @return string|null
     */
    public static function plainHttpUrl($url)
    {
        $url = (string) $url;
        if (stripos($url, 'https://') !== 0) {
            return null;
        }

        return 'http://' . substr($url, strlen('https://'));
    }

    /**
     * Whether a failed HTTPS GET may be retried once over plain HTTP.
     *
     * Deliberately narrow. The data is public (TLE/catalogue), so integrity is
     * the parser's job (TLE checksums, JSON shape), but credentials are not:
     * space-track.org is excluded unconditionally, and the host must be on the
     * allowlist. The fallback never follows a redirect, because an HTTP->HTTPS
     * redirect leads straight back into the TLS path that just failed.
     *
     * @param string $url
     * @return bool
     */
    public static function allowsInsecureFallback($url)
    {
        if (!(bool) Config::get('http.insecure_fallback', true)) {
            return false;
        }
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        if ($host === '' || stripos($host, 'space-track.org') !== false) {
            return false;
        }
        $allowed = Config::get('http.insecure_fallback_hosts', self::INSECURE_FALLBACK_HOSTS);
        foreach ((array) $allowed as $candidate) {
            $candidate = strtolower(trim((string) $candidate));
            if ($candidate !== '' && ($host === $candidate || substr($host, -strlen('.' . $candidate)) === '.' . $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $url
     * @param array  $opts
     * @return array{ok:bool,status:int,body:string,error:string,errno:int,ms:int,bytes:int}
     */
    public static function get($url, array $opts = array())
    {
        if (!function_exists('curl_init')) {
            return self::curlMissing();
        }

        return self::withRetries($url, self::normalizeOptions($opts));
    }

    /**
     * POST a JSON document and treat 200 or 202 as success.
     *
     * IndexNow is the reason this exists: it takes a JSON body and answers **202
     * Accepted** (not 200) with an empty body when the submission was queued. The
     * GET path's "status === 200 and a non-empty body" rule would call that a
     * failure, and a successful submission reported as a failure is worse than no
     * submission at all. The rule is scoped to this method: every existing caller
     * of get() keeps the strict one.
     *
     * @param string $url
     * @param string $body raw JSON
     * @param array  $opts
     * @return array{ok:bool,status:int,body:string,error:string,errno:int,ms:int,bytes:int,url:string}
     */
    public static function post($url, $body, array $opts = array())
    {
        if (!function_exists('curl_init')) {
            return self::curlMissing();
        }

        $opts = self::normalizeOptions($opts);
        $opts['method'] = 'POST';
        $opts['body'] = (string) $body;
        $opts['ok_status'] = array(200, 202);
        // The error body of a rejected submission is the only diagnostic there is
        // (400/403/422 each mean a different mistake), so it is always kept.
        $opts['keep_error_body'] = true;
        if ($opts['accept'] === '') {
            $opts['accept'] = 'application/json';
        }
        $opts['headers'][] = 'Content-Type: application/json; charset=utf-8';

        return self::withRetries($url, $opts);
    }

    /**
     * The retry loop, shared by get() and post() so the two cannot drift.
     */
    private static function withRetries($url, array $opts)
    {
        $attempts = $opts['retries'] + 1;
        $result = self::emptyResult();
        $fallbackDone = false;
        $method = isset($opts['method']) ? (string) $opts['method'] : 'GET';

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $result = self::execute($url, $opts);
            if ($result['ok']) {
                return $result;
            }
            // A GET whose transport failed may be tried once over plain HTTP.
            // This exists because some upstreams only break the TLS path for a
            // particular egress (and SatNOGS, measured 2026-12-11, completes the
            // handshake but never answers the request). It never runs for POST,
            // never for space-track, and it never follows a redirect: an
            // HTTP->HTTPS redirect would walk back into the failure.
            if (!$fallbackDone && $method === 'GET' && (int) $result['status'] === 0) {
                $fallbackDone = true;
                $plain = self::insecureAttempt($url, $opts);
                if ($plain !== null && !empty($plain['ok'])) {
                    return $plain;
                }
                if ($plain !== null && !empty($plain['https_only'])) {
                    return $result;
                }
            }
            // Do not retry on client errors (4xx) - they will not heal.
            if ($result['status'] >= 400 && $result['status'] < 500) {
                return $result;
            }
            if ($attempt < $attempts) {
                usleep($opts['retry_delay'] * 1000 * $attempt);
                Logger::debug('upstream_retry', array('url' => $url, 'attempt' => $attempt, 'error' => $result['error']));
            }
        }

        return $result;
    }

    /**
     * Fetch several URLs in parallel.
     *
     * @param array<string,string> $urls key => url
     * @param array                $opts
     * @return array<string,array>
     */
    public static function getMany(array $urls, array $opts = array())
    {
        if (!function_exists('curl_multi_init')) {
            $out = array();
            foreach ($urls as $key => $url) {
                $out[$key] = self::curlMissing() + array('url' => $url);
            }

            return $out;
        }

        $opts = self::normalizeOptions($opts);
        $multi = curl_multi_init();
        $handles = array();
        $buffers = array();
        $results = array();

        foreach ($urls as $key => $url) {
            $ch = self::prepare($url, $opts);
            $buffers[$key] = '';
            $maxBytes = $opts['max_bytes'];
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, $chunk) use (&$buffers, $key, $maxBytes) {
                if (strlen($buffers[$key]) + strlen($chunk) > $maxBytes) {
                    return 0; // abort over-sized transfer
                }
                $buffers[$key] .= $chunk;

                return strlen($chunk);
            });
            curl_multi_add_handle($multi, $ch);
            $handles[$key] = array('handle' => $ch, 'url' => $url);
        }

        $running = 0;
        $startedAt = microtime(true);
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                // 1s cap keeps a hung upstream from blocking the whole request.
                if (curl_multi_select($multi, 1.0) === -1) {
                    usleep(1000);
                }
            }
            if ($status !== CURLM_OK) {
                break;
            }
        } while ($running > 0);

        foreach ($handles as $key => $meta) {
            $ch = $meta['handle'];
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $ms = (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
            $body = $buffers[$key];
            $ok = ($errno === 0 && $status === 200 && $body !== '');

            $results[$key] = array(
                'ok'     => $ok,
                'status' => $status,
                'body'   => $ok ? $body : '',
                'error'  => $ok ? '' : ($error !== '' ? $error : 'HTTP ' . $status),
                'errno'  => $errno,
                'ms'     => $ms,
                'bytes'  => strlen($body),
                'url'    => $meta['url'],
            );

            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }

        curl_multi_close($multi);

        // One parallel retry round for transient failures.
        if ($opts['retries'] > 0) {
            $retry = array();
            foreach ($results as $key => $result) {
                if (!$result['ok'] && ($result['status'] === 0 || $result['status'] >= 500)) {
                    $retry[$key] = $urls[$key];
                }
            }
            if (!empty($retry)) {
                usleep($opts['retry_delay'] * 1000);
                $second = self::getManyOnce($retry, $opts);
                foreach ($second as $key => $result) {
                    if ($result['ok']) {
                        $results[$key] = $result;
                    }
                }
            }
        }

        Logger::debug('upstream_batch_done', array(
            'total_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'ok'       => count(array_filter($results, static function ($r) {
                return $r['ok'];
            })),
        ));

        return $results;
    }

    /**
     * Single retry round without recursion into the retry logic.
     */
    private static function getManyOnce(array $urls, array $opts)
    {
        $saved = $opts['retries'];
        $opts['retries'] = 0;
        $multi = curl_multi_init();
        $handles = array();
        $buffers = array();

        foreach ($urls as $key => $url) {
            $ch = self::prepare($url, $opts);
            $buffers[$key] = '';
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, $chunk) use (&$buffers, $key) {
                $buffers[$key] .= $chunk;

                return strlen($chunk);
            });
            curl_multi_add_handle($multi, $ch);
            $handles[$key] = $ch;
        }

        $running = 0;
        do {
            curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0);

        $results = array();
        foreach ($handles as $key => $ch) {
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $results[$key] = array(
                'ok'     => ($errno === 0 && $status === 200 && $buffers[$key] !== ''),
                'status' => $status,
                'body'   => ($errno === 0 && $status === 200) ? $buffers[$key] : '',
                'error'  => $error !== '' ? $error : 'HTTP ' . $status,
                'errno'  => $errno,
                'ms'     => (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
                'bytes'  => strlen($buffers[$key]),
                'url'    => $urls[$key],
            );
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        $opts['retries'] = $saved;

        return $results;
    }

    /**
     * One plain-HTTP attempt for a URL whose HTTPS transport just failed.
     *
     * @param string $url    the original https URL
     * @param array  $opts   normalized options of the failed request
     * @return array{ok:bool}|array{ok:bool,https_only:true}|null null when not applicable
     */
    private static function insecureAttempt($url, array $opts)
    {
        $plain = self::plainHttpUrl($url);
        if ($plain === null || !self::allowsInsecureFallback($url)) {
            return null;
        }
        $attempt = $opts;
        $attempt['follow'] = false;
        $attempt['timeout'] = min((int) $opts['timeout'], 10);
        $attempt['connect_timeout'] = min((int) $opts['connect_timeout'], 5);
        $attempt['ok_status'] = array(200);
        $attempt['retries'] = 0;

        $result = self::execute($plain, $attempt);
        if (!empty($result['ok'])) {
            $result['insecure'] = true;
            Logger::warning('insecure_fallback_used', array(
                'url'   => $url,
                'plain' => $plain,
                'bytes' => $result['bytes'],
            ));

            return $result;
        }
        if (in_array((int) $result['status'], array(301, 302, 303, 307, 308), true)) {
            Logger::warning('insecure_fallback_rejected', array(
                'url'    => $url,
                'status' => (int) $result['status'],
            ));

            return array('ok' => false, 'https_only' => true);
        }
        Logger::debug('insecure_fallback_failed', array('url' => $url, 'error' => $result['error']));

        return array('ok' => false);
    }

    private static function execute($url, array $opts)
    {
        $ch = self::prepare($url, $opts);
        $body = '';
        $maxBytes = $opts['max_bytes'];
        $aborted = false;
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, $chunk) use (&$body, $maxBytes, &$aborted) {
            if (strlen($body) + strlen($chunk) > $maxBytes) {
                $aborted = true;

                return 0;
            }
            $body .= $chunk;

            return strlen($chunk);
        });

        $started = microtime(true);
        $ok = curl_exec($ch);
        $ms = (int) round((microtime(true) - $started) * 1000);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($aborted) {
            $error = 'response exceeded ' . $maxBytes . ' bytes';
            $errno = 0;
            $status = 0;
        }

        $success = ($ok !== false && $errno === 0
            && in_array($status, isset($opts['ok_status']) ? (array) $opts['ok_status'] : array(200), true)
            // A POST may answer 202 with an empty body; a GET that answers 200 with
            // an empty body is still a failure.
            && ($body !== '' || (isset($opts['method']) && (string) $opts['method'] === 'POST')));

        return array(
            'ok'     => $success,
            'status' => $status,
            // See `keep_error_body` in normalizeOptions: a caller that relays
            // upstream responses needs the body of a 4xx, everyone else does not.
            'body'   => ($success || !empty($opts['keep_error_body'])) ? $body : '',
            'error'  => $success ? '' : ($error !== '' ? $error : 'HTTP ' . $status),
            'errno'  => $errno,
            'ms'     => $ms,
            'bytes'  => strlen($body),
            'url'    => $url,
        );
    }

    private static function prepare($url, array $opts)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, $opts['timeout']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $opts['connect_timeout']);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, !empty($opts['follow']));
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_USERAGENT, $opts['user_agent']);
        curl_setopt($ch, CURLOPT_ENCODING, ''); // accept and decode gzip/deflate/br
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $opts['verify_tls'] ? 1 : 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $opts['verify_tls'] ? 2 : 0);
        curl_setopt($ch, CURLOPT_FAILONERROR, false);
        curl_setopt($ch, CURLOPT_HEADER, false);
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        if ($opts['ca_bundle'] !== '') {
            curl_setopt($ch, CURLOPT_CAINFO, $opts['ca_bundle']);
        }

        $headers = array();
        if ($opts['accept'] !== '') {
            $headers[] = 'Accept: ' . $opts['accept'];
        }
        foreach ($opts['headers'] as $header) {
            $headers[] = $header;
        }
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        // A raw body with an explicit Content-Type (set by post()'s caller-supplied
        // headers) rather than an array: curl would otherwise send
        // application/x-www-form-urlencoded, which IndexNow rejects.
        if (isset($opts['method']) && strtoupper((string) $opts['method']) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) (isset($opts['body']) ? $opts['body'] : ''));
        }

        return $ch;
    }

    private static function normalizeOptions(array $opts)
    {
        $defaults = array(
            'timeout'         => (int) Config::get('http.timeout', 20),
            'connect_timeout' => (int) Config::get('http.connect_timeout', 8),
            'user_agent'      => (string) Config::get('http.user_agent', 'HAM-Service-Network-Satellite'),
            'verify_tls'      => (bool) Config::get('http.verify_tls', true),
            'ca_bundle'       => (string) Config::get('http.ca_bundle', ''),
            'retries'         => (int) Config::get('http.retries', 2),
            'retry_delay'     => (int) Config::get('http.retry_delay', 250),
            'max_bytes'       => (int) Config::get('http.max_bytes', 33554432),
            // Only the insecure fallback turns this off: it must see a 301
            // instead of following it back into the HTTPS path.
            'follow'          => true,
            'accept'          => '',
            'headers'         => array(),
            // Keep the response body even when the status is not 200.
            //
            // Default false, because a body on a failed fetch is usually an error
            // page and every existing caller reads `body` only when `ok` is true.
            // A PROXY needs the opposite: AMSAT answers "no such satellite" with
            // `404` and a JSON document that is itself the answer, and discarding it
            // turned a relayable 404 into our own 503 (measured 2026-11-03).
            'keep_error_body' => false,
        );

        return $opts + $defaults;
    }

    private static function emptyResult()
    {
        return array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'not attempted', 'errno' => 0, 'ms' => 0, 'bytes' => 0, 'url' => '', 'insecure' => false);
    }

    /**
     * Uniform failure when the cURL extension is not installed.
     *
     * @return array{ok:bool,status:int,body:string,error:string,errno:int,ms:int,bytes:int,url:string}
     */
    private static function curlMissing()
    {
        Logger::error('curl_extension_missing');

        return array(
            'ok'     => false,
            'status' => 0,
            'body'   => '',
            'error'  => 'the PHP cURL extension is not installed',
            'errno'  => 0,
            'ms'     => 0,
            'bytes'  => 0,
            'url'    => '',
        );
    }

    /**
     * Source definition -> request options.
     */
    public static function optionsForSource(array $source, array $overrides = array())
    {
        return $overrides + array(
            'accept' => isset($source['accept']) ? $source['accept'] : '',
        );
    }
}
