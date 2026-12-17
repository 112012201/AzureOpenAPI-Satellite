<?php

namespace SatApi\Data;

use SatApi\Config;

/**
 * Last refresh attempt per dataset, persisted so the board can say ERROR long
 * after the failed fetch (the cache it kept may still be valid for hours).
 *
 * This is deliberately not the metrics document: metrics are counters written by
 * every request and can be overwritten by a concurrent flush, while this is the
 * single outcome of the last attempt for one source.
 */
final class RefreshState
{
    public static function record($source, $ok, $error = '', $replaced = false, $scope = 'upstream', $replacedUntil = 0)
    {
        $file = self::file($source);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $payload = json_encode(array(
            'at'       => time(),
            'ok'       => (bool) $ok,
            'error'    => substr((string) $error, 0, 200),
            'replaced'       => (bool) $replaced,
            'replaced_until' => (int) $replacedUntil,
            'scope'          => (string) $scope,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return;
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0664);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $owner = @fileowner((string) Config::path('data'));
            if ($owner !== false && $owner > 0) {
                @chown($tmp, $owner);
            }
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /** @return array{at:int,ok:bool,error:string,replaced:bool,replaced_until:int,scope:string}|null */
    public static function get($source)
    {
        $file = self::file($source);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['at'])) {
            return null;
        }

        return array(
            'at'       => (int) $data['at'],
            'ok'       => !empty($data['ok']),
            'error'    => isset($data['error']) ? (string) $data['error'] : '',
            'replaced'       => !empty($data['replaced']),
            'replaced_until' => isset($data['replaced_until']) ? (int) $data['replaced_until'] : 0,
            'scope'          => isset($data['scope']) ? (string) $data['scope'] : 'upstream',
        );
    }

    /** @return array{finished_at:int,ok:bool}|null */
    public static function warmup()
    {
        $file = self::stateDir() . '/warmup.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['finished_at'])) {
            return null;
        }

        return array('finished_at' => (int) $data['finished_at'], 'ok' => !empty($data['ok']));
    }

    private static function file($source)
    {
        $safe = preg_replace('/[^a-z0-9_]/i', '', (string) $source);

        return self::stateDir() . '/refresh/' . $safe . '.json';
    }

    private static function stateDir()
    {
        return rtrim((string) Config::get('status.state_dir', Config::path('data/state')), '/');
    }
}
