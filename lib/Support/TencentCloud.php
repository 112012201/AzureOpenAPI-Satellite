<?php

namespace SatApi\Support;

use SatApi\Config;

/**
 * Minimal Tencent Cloud API 3.0 client (TC3-HMAC-SHA256 signing).
 *
 * Only what the CDN statistics refresh needs: one POST action, JSON in/out, no
 * SDK dependency. Credentials come from conf/cdn.php (0600, outside the repo)
 * or the usual TENCENTCLOUD_* environment variables; they are never logged,
 * returned, or included in an exception message.
 */
final class TencentCloud
{
    /** @var array|null */
    private static $credentials = null;

    /**
     * Load the Tencent Cloud credentials from conf/cdn.php or the environment.
     *
     * @return array<string,string>
     */
    public static function credentials()
    {
        if (self::$credentials !== null) {
            return self::$credentials;
        }

        $out = array('secret_id' => '', 'secret_key' => '', 'token' => '');
        $section = array();
        $file = Config::path('conf/cdn.php');
        if (is_file($file)) {
            $data = @include $file;
            if (is_array($data)) {
                $section = (isset($data['tencentcloud']) && is_array($data['tencentcloud']))
                    ? $data['tencentcloud']
                    : $data;
            }
        }
        foreach (array('secret_id', 'secret_key', 'token') as $key) {
            if (isset($section[$key]) && is_string($section[$key])) {
                $out[$key] = trim($section[$key]);
            }
        }

        if ($out['secret_id'] === '') {
            foreach (array('TENCENTCLOUD_SECRET_ID', 'TENCENT_SECRET_ID') as $env) {
                $value = getenv($env);
                if (is_string($value) && trim($value) !== '') {
                    $out['secret_id'] = trim($value);
                    break;
                }
            }
        }
        if ($out['secret_key'] === '') {
            foreach (array('TENCENTCLOUD_SECRET_KEY', 'TENCENT_SECRET_KEY') as $env) {
                $value = getenv($env);
                if (is_string($value) && trim($value) !== '') {
                    $out['secret_key'] = trim($value);
                    break;
                }
            }
        }
        if ($out['token'] === '') {
            foreach (array('TENCENTCLOUD_TOKEN', 'TENCENT_TOKEN') as $env) {
                $value = getenv($env);
                if (is_string($value) && trim($value) !== '') {
                    $out['token'] = trim($value);
                    break;
                }
            }
        }

        self::$credentials = $out;

        return $out;
    }

    public static function configured()
    {
        $c = self::credentials();

        return $c['secret_id'] !== '' && $c['secret_key'] !== '';
    }

    /**
     * Call one API action. Returns the Response object as an array.
     *
     * @param string $service  'cdn' or 'teo'
     * @param string $action   e.g. DescribeCdnData
     * @param string $version  e.g. 2018-06-06
     * @param array  $payload  Action-specific body
     * @param string $region   optional X-TC-Region
     * @return array<string,mixed>
     * @throws \RuntimeException on transport/API error (message has no credentials)
     */
    public static function call($service, $action, $version, array $payload, $region = '')
    {
        $creds = self::credentials();
        if ($creds['secret_id'] === '' || $creds['secret_key'] === '') {
            throw new \RuntimeException('Tencent Cloud credentials are not configured');
        }
        $hosts = array(
            'cdn' => 'cdn.tencentcloudapi.com',
            'teo' => 'teo.tencentcloudapi.com',
        );
        $host = isset($hosts[$service]) ? $hosts[$service] : 'tencentcloudapi.com';

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw new \RuntimeException('Could not encode the request body');
        }

        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $contentType = 'application/json; charset=utf-8';
        $canonicalHeaders = 'content-type:' . $contentType . "\n" . 'host:' . $host . "\n";
        $signedHeaders = 'content-type;host';
        $canonicalRequest = "POST\n/\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n"
            . hash('sha256', $body);
        $credentialScope = $date . '/' . $service . '/tc3_request';
        $stringToSign = "TC3-HMAC-SHA256\n" . $timestamp . "\n" . $credentialScope . "\n"
            . hash('sha256', $canonicalRequest);
        $secretDate = hash_hmac('sha256', $date, 'TC3' . $creds['secret_key'], true);
        $secretService = hash_hmac('sha256', $service, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature = hash_hmac('sha256', $stringToSign, $secretSigning);
        $authorization = 'TC3-HMAC-SHA256 Credential=' . $creds['secret_id'] . '/' . $credentialScope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $headers = array(
            'Authorization: ' . $authorization,
            'Content-Type: ' . $contentType,
            'Host: ' . $host,
            'X-TC-Action: ' . $action,
            'X-TC-Timestamp: ' . $timestamp,
            'X-TC-Version: ' . $version,
        );
        if ($region !== '') {
            $headers[] = 'X-TC-Region: ' . $region;
        }
        if ($creds['token'] !== '') {
            $headers[] = 'X-TC-Token: ' . $creds['token'];
        }

        $raw = null;
        $status = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init('https://' . $host . '/');
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                throw new \RuntimeException('Tencent Cloud transport error: ' . ($curlError !== '' ? $curlError : 'no response'));
            }
        } else {
            $context = stream_context_create(array(
                'http' => array(
                    'method'  => 'POST',
                    'header'  => implode("\r\n", $headers),
                    'content' => $body,
                    'timeout' => 12,
                    'ignore_errors' => true,
                ),
            ));
            $raw = @file_get_contents('https://' . $host . '/', false, $context);
            if ($raw === false) {
                throw new \RuntimeException('Tencent Cloud transport error');
            }
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
                $status = (int) $m[1];
            }
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || !isset($decoded['Response']) || !is_array($decoded['Response'])) {
            throw new \RuntimeException('Tencent Cloud returned an invalid response (HTTP ' . $status . ')');
        }
        $response = $decoded['Response'];
        if (isset($response['Error']) && is_array($response['Error'])) {
            $code = isset($response['Error']['Code']) ? (string) $response['Error']['Code'] : 'Error';
            $message = isset($response['Error']['Message']) ? (string) $response['Error']['Message'] : '';
            throw new \RuntimeException($action . ' failed: ' . $code . ($message !== '' ? ' - ' . $message : ''));
        }
        if ($status >= 400 && $status !== 0) {
            throw new \RuntimeException($action . ' returned HTTP ' . $status);
        }

        return $response;
    }
}
