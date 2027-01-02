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
        $resolved = self::resolve($id);
        if ($resolved === null || !$resolved['active']) {
            return null;
        }

        return $resolved;
    }

    /**
     * One state, with the schedule applied at the moment of reading.
     *
     * A window has an optional start. Before it, the endpoint is NOT in
     * maintenance — traffic flows — but the state still exists so the operator can
     * see what is coming. After the end it is deleted, by whichever read notices
     * first. There is no daemon to forget to run.
     *
     * @return array{message:string,source:string,start_at:int,until:int,active:bool,scheduled:bool,starts_in:int,remaining:int}|null
     */
    private static function resolve($id)
    {
        if (self::$cache === null) {
            self::$cache = array();
        }
        if (array_key_exists($id, self::$cache)) {
            return self::$cache[$id];
        }

        $now = time();
        $state = self::read($id);

        if ($state !== null && $state['until'] > 0 && $state['until'] <= $now) {
            // The window is over. Deleting both copies here -- rather than hoping
            // the next writer does it -- is what makes the end exact and stable:
            // without this, the file copy outlived the Redis TTL and kept the
            // endpoint in maintenance forever (measured 2026-12-09).
            self::purge($id);
            $state = null;
        }

        if ($state !== null) {
            if ($state['message'] === '') {
                $state['message'] = self::defaultMessage($id);
            }
            $scheduled = $state['start_at'] > $now;
            $state['active'] = !$scheduled;
            $state['scheduled'] = $scheduled;
            $state['starts_in'] = $scheduled ? $state['start_at'] - $now : 0;
            $state['remaining'] = $state['until'] > 0 ? max(0, $state['until'] - $now) : 0;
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
                            'message'  => $value,
                            'start_at' => 0,
                            'until'    => $ttl > 0 ? time() + $ttl : 0,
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
                    $state = array('message' => $raw, 'start_at' => 0, 'until' => 0);
                }
                $state['source'] = 'file';

                return $state;
            }
        }

        return null;
    }

    /**
     * @param string $raw
     * @return array{message:string,start_at:int,until:int}|null null for the legacy plain-text shape
     */
    private static function decode($raw)
    {
        $data = json_decode($raw, true);
        if (!is_array($data) || !array_key_exists('until', $data)) {
            return null;
        }

        // v1 states have no start_at: they started when they were written.
        $startAt = isset($data['start_at'])
            ? (int) $data['start_at']
            : (isset($data['set_at']) ? (int) $data['set_at'] : 0);

        return array(
            'message' => isset($data['message']) ? (string) $data['message'] : '',
            'start_at' => max(0, $startAt),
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
            Response::raw(
                self::html($status['message'], $id, $retry, (int) $status['until']),
                'text/html; charset=utf-8',
                503,
                $headers
            );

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
        foreach (self::ENDPOINTS as $id) {
            $resolved = self::resolve($id);
            $active = $resolved !== null && $resolved['active'];
            $scheduled = $resolved !== null && $resolved['scheduled'];
            $out[$id] = array(
                'endpoint' => $id,
                'enabled'  => $active,
                'scheduled' => $scheduled,
                'message'  => $resolved !== null ? $resolved['message'] : '',
                'source'   => $resolved !== null ? $resolved['source'] : '',
                // A countdown the caller can trust: `until` is the stored epoch,
                // not "now + ttl" recomputed on every read.
                'until'             => $resolved !== null && $resolved['until'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $resolved['until']) : null,
                'remaining_seconds' => $resolved !== null && $resolved['until'] > 0 ? $resolved['remaining'] : null,
                'starts_at'         => $scheduled ? gmdate('Y-m-d\TH:i:s\Z', $resolved['start_at']) : null,
                'starts_in_seconds' => $scheduled ? $resolved['starts_in'] : null,
            );
        }

        return $out;
    }

    /**
     * @param string $id
     * @param bool   $enabled
     * @param string $message
     * @param int    $ttl      seconds; 0 means "no end" (long-term maintenance)
     * @param int    $startAt  epoch; 0 or past means "start now"
     * @return bool
     */
    public static function set($id, $enabled, $message = '', $ttl = 3600, $startAt = 0)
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

        $now = time();

        // A start in the past (or none) begins immediately; a future start is kept,
        // and the endpoint keeps serving until the clock reaches it.
        $startAt = (int) $startAt;
        if ($startAt <= 0 || $startAt < $now) {
            $startAt = $now;
        }

        // ttl 0 is a deliberate "long-term": no end, so the state never expires.
        // Otherwise the floor is one second and the ceiling is ten years; callers
        // validate and raise a readable error, this clamp only protects the store.
        $ttl = max(0, (int) $ttl);
        if ($ttl > 0) {
            $ttl = max(1, min(Duration::MAX_SECONDS, $ttl));
        }
        $until = $ttl > 0 ? $startAt + $ttl : 0;

        $payload = json_encode(
            array(
                'v'       => self::STATE_VERSION,
                'message' => $message,
                'set_at'  => $now,
                'start_at' => $startAt,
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
                // A window with an end carries a key TTL that lands on that end
                // (counted from now, because the key may be written before the
                // start). A long-term window must NOT expire, so it is a plain
                // set; the file copy carries the same state either way.
                $ok = $until > 0
                    ? (bool) $redis->setex('maintenance:' . $id, max(1, $until - $now), $payload)
                    : (bool) $redis->set('maintenance:' . $id, $payload);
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
        Logger::info('maintenance_set', array(
            'endpoint' => $id,
            'enabled'  => true,
            'ttl'      => $ttl,
            'start_at' => $startAt,
            'until'    => $until,
        ));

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
    /**
     * The page a browser gets instead of the endpoint.
     *
     * It follows the site's own language -- paper, ink, one hairline, one accent,
     * square corners -- rather than the rounded card it used to be. A visitor who
     * lands here is still on this site, and the maintenance page should not be the
     * one screen that looks like a different product.
     *
     * Everything is inline: no stylesheet, font or image request, because whatever
     * took the endpoint down may be the same thing that serves assets. The mark is
     * an inline SVG for the same reason.
     *
     * @param string $message
     * @param string $id
     * @param int    $retryAfter seconds
     * @param int    $until      epoch of the end, 0 when the window has none
     * @return string
     */
    public static function html($message, $id, $retryAfter = 120, $until = 0)
    {
        $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $safeId = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
        $serviceName = htmlspecialchars((string) Config::get('service.name', 'HAM Service Network (Satellite)'), ENT_QUOTES, 'UTF-8');
        $home = htmlspecialchars((string) Config::get('service.homepage', '/'), ENT_QUOTES, 'UTF-8');
        $docs = htmlspecialchars((string) Config::get('service.docs', '/docs.html'), ENT_QUOTES, 'UTF-8');
        $contact = htmlspecialchars((string) Config::get('service.contact', ''), ENT_QUOTES, 'UTF-8');
        $contactHtml = $contact !== '' ? ' &middot; <a href="' . $contact . '" rel="noopener">Contact</a>' : '';
        $retry = max(1, (int) $retryAfter);
        $untilValue = $until > 0 ? gmdate('Y-m-d H:i:s', (int) $until) . ' UTC' : '';
        $endLine = $untilValue !== ''
            ? '<dt>Ends</dt><dd>' . htmlspecialchars($untilValue, ENT_QUOTES, 'UTF-8') . '</dd>'
            : '<dt>Ends</dt><dd>Not scheduled <span class="muted">— this is a long-term window</span></dd>';
        // Relative on purpose: the same page is served from all three hostnames,
        // and a configured absolute URL would send two thirds of them elsewhere.
        $statusUrl = '/v1/status';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="color-scheme" content="light">
<link rel="icon" type="image/svg+xml" href="/assets/brand/satapi-mark.svg">
<link rel="alternate icon" href="/favicon.ico" sizes="16x16 32x32 48x48" type="image/x-icon">
<link rel="alternate icon" href="/favicon-32x32.png" sizes="32x32" type="image/png">
<link rel="alternate icon" href="/favicon-16x16.png" sizes="16x16" type="image/png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<title>503 - Scheduled maintenance | {$serviceName}</title>
<style>
:root{--paper:#f2f5f7;--ink:#101619;--ink-2:#59656e;--ink-3:#86929a;--rule:#dbe3e8;
 --brand:#006e7d;--panel:#eef2f4;--mono:ui-monospace,SFMono-Regular,"Cascadia Mono",Consolas,monospace}
*{box-sizing:border-box}
html,body{margin:0;background:var(--paper);color:var(--ink)}
body{font:15px/1.7 -apple-system,"Segoe UI",Roboto,"Noto Sans SC","Microsoft YaHei",system-ui,sans-serif;
 -webkit-font-smoothing:antialiased;padding:0 24px}
main{max-width:720px;margin:0 auto;padding:40px 0 64px}
a{color:var(--brand);text-decoration-thickness:1px;text-underline-offset:2px}
a:hover{color:var(--ink)}
.bar{display:flex;align-items:center;gap:12px;padding-bottom:14px;border-bottom:1px solid var(--rule)}
.mark{width:34px;height:34px;flex:none}
.brand{font-weight:600;letter-spacing:-.01em}
.brand small{display:block;font-weight:400;color:var(--ink-2);font-size:12.5px;letter-spacing:.02em}
.code{display:flex;align-items:baseline;gap:16px;margin:30px 0 6px}
.code b{font-family:var(--mono);font-size:38px;font-weight:600;letter-spacing:-.02em;line-height:1}
.code span{font-size:12.5px;letter-spacing:.1em;color:var(--ink-3)}
h1{margin:0 0 4px;font-size:22px;line-height:1.3;font-weight:600;letter-spacing:-.01em}
.lead{margin:0 0 26px;color:var(--ink-2)}
.msg{margin:0 0 26px;padding:14px 18px;background:var(--panel);border-left:2px solid var(--brand)}
.msg p{margin:0}
dl{display:grid;grid-template-columns:112px minmax(0,1fr);margin:0 0 28px;border-top:1px solid var(--rule)}
dt,dd{margin:0;padding:9px 0;border-bottom:1px solid var(--rule)}
dt{color:var(--ink-2);font-size:13.5px}
dd{font-family:var(--mono);font-size:13.5px;overflow-wrap:anywhere}
dd.plain{font-family:inherit}
.muted{color:var(--ink-3)}
.actions{display:flex;flex-wrap:wrap;gap:10px}
.actions a{display:inline-block;padding:9px 16px;border:1px solid var(--rule);background:#fff;
 color:var(--ink);text-decoration:none;font-size:13.5px}
.actions a:hover{border-color:var(--brand);color:var(--brand)}
.actions a.primary{background:var(--brand);border-color:var(--brand);color:#fff}
.actions a.primary:hover{background:#005762;border-color:#005762;color:#fff}
footer{margin-top:40px;padding-top:14px;border-top:1px solid var(--rule);
 display:flex;flex-wrap:wrap;gap:8px 24px;font-size:12.5px;color:var(--ink-3)}
@media (max-width:520px){dl{grid-template-columns:1fr}dt{padding-bottom:0;border-bottom:0}
 main{padding-top:28px}.code b{font-size:32px}}
</style>
</head>
<body>
<main role="main">
  <div class="bar">
    <svg class="mark" viewBox="0 0 64 64" aria-hidden="true" focusable="false">
      <path d="M20 3H61V44L44 61H3V20Z" fill="#006E7D"></path>
      <path d="M12 50C22 34 34 24 50 16" fill="none" stroke="#F3F6F8" stroke-width="7" stroke-linecap="round"></path>
      <circle cx="50" cy="16" r="6.8" fill="#7C3AED"></circle>
    </svg>
    <div class="brand">{$serviceName}<small>Satellite orbit and metadata API</small></div>
  </div>

  <div class="code"><b>503</b><span>SERVICE UNAVAILABLE</span></div>
  <h1>Endpoint under maintenance</h1>
  <p class="lead">This route is temporarily paused by the operator. Clients that retry after the interval below will find it again.</p>

  <div class="msg"><p>{$safeMessage}</p></div>

  <dl>
    <dt>Endpoint</dt><dd>{$safeId}</dd>
    <dt>Retry after</dt><dd>{$retry}s</dd>
    {$endLine}
    <dt>Status</dt><dd class="plain"><a href="{$statusUrl}">{$statusUrl}</a></dd>
  </dl>

  <div class="actions">
    <a class="primary" href="/">Back to the site</a>
    <a href="{$docs}">API docs</a>
    <a href="/openapi.yaml">OpenAPI</a>
  </div>

  <footer>
    <span>HTTP 503 &middot; Retry-After: {$retry}</span>
    <span><a href="{$home}">{$home}</a>{$contactHtml}</span>
  </footer>
</main>
</body>
</html>
HTML;
    }
}
