<?php

namespace SatApi\Support;

use SatApi\Cache\Store;
use SatApi\Config;
use SatApi\Http\Request;
use SatApi\Http\Response;
use SatApi\Logger;

/**
 * Per-endpoint maintenance switches.
 *
 * Storage is intentionally compatible with the previous implementation:
 *   - Redis key  maintenance:<endpoint>   (DB 8, no namespace prefix)
 *   - file       data/.maintenance_<endpoint>
 * so existing operator tooling keeps working, while the new admin API
 * (POST /v1/maintenance, bearer token) can also toggle them.
 */
final class Maintenance
{
    /**
     * Endpoints that can be switched off individually.
     *
     * The orbit feed's ids follow the OIF naming the public paths use
     * (`/v1/soi`), not the retired `tle` prefix: the id is what an operator
     * passes to `--enable=` and reads back from `/v1/maintenance`, so it is a
     * user-facing name. Cache keys and CLI `--target=` values keep saying
     * `tle_*`; those are storage and dataset names, not maintenance nodes.
     */
    const ENDPOINTS = array(
        'oif_merge',
        'oif_weather',
        'oif_amateur',
        'oif_amsat',
        'oif_satnogs',
        'satnogs_satellites',
        'satnogs_transmitters',
        // AMSAT's own v1 API, relayed by Api\Endpoints\AmsatProxy -- the one AMSAT
        // route this project still serves, and the switch that actually takes it
        // down. `amsat_status` belongs to the scraped status surface that was
        // retired with /v1/soi; it is kept in the list because registries are
        // append-only here, but nothing enforces it.
        'amsat_api',
        'amsat_status',
        'health',
    );

    private static $cache = null;

    /** Shape written by this version; a bare message is the legacy shape. */
    const STATE_VERSION = 1;

    public static function isKnown($id)
    {
        return in_array($id, self::ENDPOINTS, true);
    }

    /**
     * Drop the state cache.
     *
     * The cache is per REQUEST: a PHP-FPM worker starts empty and dies with the
     * request, so one request answers from one read. A process that lives for
     * weeks is the other case — bin/ws-server.php samples /v1/health, which lists
     * every state, and without this it would keep reporting the window it read at
     * boot and never see one that started afterwards. Same contract as
     * Store::forget().
     */
    public static function forget()
    {
        self::$cache = null;
    }

    /**
     * Current state of one endpoint, or null when it is live.
     *
     * `until` is an ABSOLUTE epoch stored with the state, not "now + whatever the
     * backend says is left". That is what makes the window end at the second it
     * was asked to end at, on both backends, and survive a restart of either.
     *
     * @return array{message:string,until:int,source:string,remaining:int}|null
     */
    public static function status($id)
    {
        if (self::$cache === null) {
            self::$cache = array();
        }
        if (array_key_exists($id, self::$cache)) {
            return self::$cache[$id];
        }

        $state = self::read($id);

        // The window is over. Deleting both copies here -- rather than hoping the
        // next writer does it -- is what makes the end exact and stable: without
        // this, the file copy outlived the Redis TTL and kept the endpoint in
        // maintenance forever (measured 2026-12-09).
        if ($state !== null && $state['until'] > 0 && $state['until'] <= time()) {
            self::purge($id);
            $state = null;
        }

        if ($state !== null) {
            if ($state['message'] === '') {
                $state['message'] = self::defaultMessage($id);
            }
            $state['remaining'] = $state['until'] > 0 ? max(0, $state['until'] - time()) : 0;
        }

        self::$cache[$id] = $state;

        return $state;
    }

    /**
     * Read the stored state without deciding whether it is still active.
     *
     * Redis first, then the file: the two are written together, so disagreement
     * means one backend lost a write, and the Redis copy is the newer one.
     *
     * @return array{message:string,until:int,source:string}|null
     */
    private static function read($id)
    {
        $redis = Store::redisClient();
        if ($redis !== false) {
            try {
                $value = $redis->get('maintenance:' . $id);
                if (is_string($value) && $value !== '') {
                    $state = self::decode($value);
                    if ($state === null) {
                        // Legacy shape: the value WAS the message and the key's TTL
                        // was the only deadline. Keep reading it so a rollout does
                        // not strand a window that is already running.
                        $ttl = (int) $redis->ttl('maintenance:' . $id);
                        $state = array(
                            'message' => $value,
                            'until'   => $ttl > 0 ? time() + $ttl : 0,
                        );
                    }
                    $state['source'] = 'redis';

                    return $state;
                }
            } catch (\Throwable $e) {
                Logger::warning('maintenance_redis_read_failed', array('error' => $e->getMessage()));
            }
        }

        $file = self::flagPath($id);
        if (is_file($file)) {
            $raw = trim((string) @file_get_contents($file));
            if ($raw !== '') {
                $state = self::decode($raw);
                if ($state === null) {
                    // Legacy file flag: no deadline was ever stored, so it cannot
                    // expire on its own. Re-setting the switch gives it one.
                    $state = array('message' => $raw, 'until' => 0);
                }
                $state['source'] = 'file';

                return $state;
            }
        }

        return null;
    }

    /**
     * @param string $raw
     * @return array{message:string,until:int}|null null for the legacy plain-text shape
     */
    private static function decode($raw)
    {
        $data = json_decode($raw, true);
        if (!is_array($data) || !array_key_exists('until', $data)) {
            return null;
        }

        return array(
            'message' => isset($data['message']) ? (string) $data['message'] : '',
            'until'   => max(0, (int) $data['until']),
        );
    }

    /**
     * Remove both copies of a state. Returns whether the message can be sure the
     * state is gone.
     */
    private static function purge($id)
    {
        $ok = true;
        $redis = Store::redisClient();
        if ($redis !== false) {
            try {
                $redis->del('maintenance:' . $id);
            } catch (\Throwable $e) {
                Logger::warning('maintenance_redis_delete_failed', array('error' => $e->getMessage()));
                $ok = false;
            }
        }

        $file = self::flagPath($id);
        if (is_file($file) && !@unlink($file)) {
            $ok = false;
        }

        self::$cache = null;

        return $ok;
    }

    /**
     * Emit a 503 and stop when the endpoint is disabled.
     */
    public static function enforce($id, Request $request)
    {
        $status = self::status($id);
        if ($status === null) {
            return;
        }

        $retry = $status['until'] > 0 ? max(1, $status['until'] - time()) : 120;
        $headers = array(
            'Retry-After' => (string) $retry,
            'Cache-Control' => 'no-store',
            'X-Maintenance' => $id,
        );

        Logger::info('maintenance_block', array('endpoint' => $id));

        if ($request->isBrowser() && !$request->wantsJson(false)) {
            Response::raw(self::html($status['message'], $id, $retry), 'text/html; charset=utf-8', 503, $headers);

            return;
        }

        Problem::send(
            503,
            'Service Unavailable',
            $status['message'],
            'maintenance',
            array(
                'maintenance' => array(
                    'endpoint'    => $id,
                    'retry_after' => $retry,
                    'until'       => $status['until'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $status['until']) : null,
                ),
            ),
            $headers
        );
    }

    /**
     * @return array<string,array>
     */
    public static function all()
    {
        $out = array();
        $now = time();
        foreach (self::ENDPOINTS as $id) {
            $status = self::status($id);
            $out[$id] = array(
                'endpoint' => $id,
                'enabled'  => $status !== null,
                'message'  => $status !== null ? $status['message'] : '',
                'source'   => $status !== null ? $status['source'] : '',
                // A countdown the caller can trust: `until` is the stored epoch,
                // not "now + ttl" recomputed on every read.
                'until'             => $status !== null && $status['until'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $status['until']) : null,
                'remaining_seconds' => $status !== null && $status['until'] > 0 ? max(0, $status['until'] - $now) : null,
            );
        }

        return $out;
    }

    /**
     * @param string $id
     * @param bool   $enabled
     * @param string $message
     * @param int    $ttl
     * @return bool
     */
    public static function set($id, $enabled, $message = '', $ttl = 3600)
    {
        if (!self::isKnown($id)) {
            return false;
        }

        $message = trim((string) $message);
        if ($message === '') {
            $message = self::defaultMessage($id);
        }

        if (!$enabled) {
            $ok = self::purge($id);
            Logger::info('maintenance_set', array('endpoint' => $id, 'enabled' => false, 'ttl' => 0));

            return $ok;
        }

        // The floor is one second (short windows are how the countdown is tested
        // and how an operator parks an endpoint for a single probe); the ceiling
        // is Duration's ten years. Callers validate and raise a readable error;
        // this clamp only keeps a bad number out of the store.
        $ttl = max(1, min(Duration::MAX_SECONDS, (int) $ttl));
        $now = time();
        $until = $now + $ttl;
        $payload = json_encode(
            array(
                'v'       => self::STATE_VERSION,
                'message' => $message,
                'set_at'  => $now,
                'until'   => $until,
                'ttl'     => $ttl,
            ),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($payload === false) {
            return false;
        }

        $ok = false;
        $redis = Store::redisClient();
        if ($redis !== false) {
            try {
                // The key's TTL matches the window, so Redis forgets the state at
                // the same second the stored `until` says it ends.
                $ok = (bool) $redis->setex('maintenance:' . $id, $ttl, $payload);
            } catch (\Throwable $e) {
                Logger::warning('maintenance_redis_write_failed', array('error' => $e->getMessage()));
                $ok = false;
            }
        }

        $file = self::flagPath($id);
        if (@file_put_contents($file, $payload, LOCK_EX) === false && !$ok) {
            return false;
        }

        self::$cache = null;
        Logger::info('maintenance_set', array('endpoint' => $id, 'enabled' => true, 'ttl' => $ttl, 'until' => $until));

        return true;
    }

    private static function flagPath($id)
    {
        $dir = (string) Config::get('maintenance.dir', Config::path('data'));
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }

        return rtrim($dir, "/\\") . '/.maintenance_' . $id;
    }

    public static function defaultMessage($id)
    {
        return 'The ' . $id . ' endpoint is temporarily unavailable for scheduled maintenance. Please retry later.';
    }

    /**
     * Self-contained maintenance page (no CDN, respects prefers-color-scheme).
     */
    public static function html($message, $id, $retryAfter = 120)
    {
        $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $safeId = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        $home = htmlspecialchars((string) Config::get('service.homepage', '/'), ENT_QUOTES, 'UTF-8');
        $docs = htmlspecialchars((string) Config::get('service.docs', '/docs.html'), ENT_QUOTES, 'UTF-8');
        $contact = htmlspecialchars((string) Config::get('service.contact', ''), ENT_QUOTES, 'UTF-8');
        $contactHtml = $contact !== '' ? ' &middot; <a href="' . $contact . '" rel="noopener">Contact</a>' : '';
        $retry = (int) $retryAfter;

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>503 - Scheduled maintenance | AzureOpenAPI for Satellite</title>
<style>
:root{color-scheme:light dark;--bg:#f6f7f9;--fg:#111827;--muted:#6b7280;--card:#ffffff;--line:#e5e7eb;--accent:#0891b2}
@media (prefers-color-scheme:dark){:root{--bg:#0b1120;--fg:#e5e7eb;--muted:#9ca3af;--card:#111827;--line:#1f2937;--accent:#22d3ee}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;background:var(--bg);color:var(--fg);
 font:16px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans SC","Microsoft YaHei",sans-serif;padding:24px}
.card{max-width:640px;width:100%;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:32px;
 box-shadow:0 10px 30px rgba(2,6,23,.08)}
.badge{display:inline-flex;align-items:center;gap:8px;font-size:12px;letter-spacing:.08em;text-transform:uppercase;
 color:var(--accent);border:1px solid currentColor;border-radius:999px;padding:4px 10px;font-weight:600}
h1{font-size:1.6rem;margin:18px 0 8px}
p{margin:0 0 14px}
.msg{background:color-mix(in srgb, var(--accent) 10%, transparent);border-left:3px solid var(--accent);
 border-radius:8px;padding:14px 16px;color:var(--fg)}
dl{display:grid;grid-template-columns:auto 1fr;gap:6px 16px;margin:18px 0 0;font-size:.92rem;color:var(--muted)}
dt{font-weight:600;color:var(--fg)}
code{background:color-mix(in srgb, var(--fg) 8%, transparent);padding:2px 6px;border-radius:6px;font-size:.9em}
footer{margin-top:22px;padding-top:16px;border-top:1px solid var(--line);font-size:.88rem;color:var(--muted);
 display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between}
a{color:var(--accent)}
</style>
</head>
<body>
<main class="card" role="main">
  <span class="badge">503 &middot; Service Unavailable</span>
  <h1>Endpoint under maintenance</h1>
  <div class="msg">{$safeMessage}</div>
  <dl>
    <dt>Endpoint</dt><dd><code>{$safeId}</code></dd>
    <dt>Retry after</dt><dd>{$retry} seconds</dd>
    <dt>Status page</dt><dd><a href="{$home}/v1/status">{$home}/v1/status</a></dd>
  </dl>
  <footer>
    <span>AzureOpenAPI for Satellite &middot; CelesTrak / AMSAT / SatNOGS</span>
    <span><a href="{$docs}">API docs</a>{$contactHtml}</span>
  </footer>
</main>
</body>
</html>
HTML;
    }
}
