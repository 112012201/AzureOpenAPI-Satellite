<?php
/**
 * Live metrics over WebSocket.
 *
 * WHY THIS EXISTS
 *   The status dashboard re-read the whole health document on every reload. Polling
 *   once a second from the browser would mean a request, a full bootstrap and a
 *   cache inventory per visitor per second. This process boots once, samples the same
 *   numbers the HTTP endpoint reads, and pushes them to whoever is listening.
 *
 * WHAT IT PUSHES
 *   Every second:  {"type":"metrics", ...}    cheap aggregate — totals, latency,
 *                                             per-dataset cache age, upstream state.
 *   Every 10s:     {"type":"snapshot", ...}   the full /v1/health document, which is
 *                                             the only place the overall verdict is
 *                                             computed. Between snapshots the last
 *                                             verdict rides along in "metrics".
 *
 *   Nothing is computed per client and nothing is stored per client beyond a socket,
 *   a read buffer and a pong deadline.
 *
 * HOW IT IS REACHED
 *   It binds loopback only. nginx terminates TLS and proxies /ws here (see
 *   conf/nginx-ws.conf.example and deploy/satapi-ws.service), which is why the
 *   daemon needs no certificate of its own.
 *
 * RUN IT
 *   php bin/ws-server.php            # foreground
 *   systemctl start satapi-ws        # deployed
 * ENV
 *   SATAPI_WS_HOST  default 127.0.0.1
 *   SATAPI_WS_PORT  default 8731
 *   SATAPI_WS_ORIGINS  comma separated allowlist for the Origin header
 */

if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use SatApi\Api\Endpoints\System;
use SatApi\Cache\Store;
use SatApi\Data\Repository;
use SatApi\Support\Maintenance;
use SatApi\Support\Metrics;

$host = getenv('SATAPI_WS_HOST') ?: '127.0.0.1';
$port = (int) (getenv('SATAPI_WS_PORT') ?: 8731);

/*
 * Origin allowlist. The metrics are public — the same numbers are on /v1/health —
 * so this is not an authorisation check; it stops a random page from opening the
 * socket on a visitor's behalf and using the site's own endpoint as a probe.
 */
$allowedOrigins = array_filter(array_map('trim', explode(',', getenv('SATAPI_WS_ORIGINS') ?: implode(',', array(
    'https://sat.hamservice.net',
    'https://sat-edge.hamservice.net',
    'https://sat-tcdn.hamservice.net',
    'https://sat-anycdn.hamservice.net',
    'https://sat-source.hamservice.net',
    'https://satellite.authskin.xyz',
    'https://satellite.api.authskin.xyz',
    'https://satellite.cdn.authskin.xyz',
    'https://satellite.db.authskin.xyz',
    'https://1.bi3cff.authskin.xyz',
    'http://127.0.0.1:8080',
    'http://localhost:8080',
)))));

const WS_MAX_CLIENTS = 200;
const WS_PING_EVERY  = 25;
const WS_DEAD_AFTER  = 70;
const WS_GUID        = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

$log = static function ($message) {
    fwrite(STDOUT, '[' . gmdate('H:i:s') . '] ' . $message . "\n");
};

$server = @stream_socket_server('tcp://' . $host . ':' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, 'cannot bind ' . $host . ':' . $port . ' — ' . $errstr . ' (' . $errno . ")\n");
    exit(1);
}
stream_set_blocking($server, false);
$log('listening on ' . $host . ':' . $port);

$stop = false;
if (function_exists('pcntl_signal')) {
    // systemd stops the unit with SIGTERM; closing the sockets makes the restart a
    // clean handover rather than a drop.
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop) { $stop = true; });
    pcntl_signal(SIGINT, static function () use (&$stop) { $stop = true; });
}

/** @var array<int, array{sock:resource, handshaked:bool, buffer:string, since:float, pong:float}> */
$clients = array();
$nextTick = microtime(true) + 1.0;
$nextSnapshot = 0.0;
$snapshot = null;
$snapshotAt = 0.0;

/* ---------------------------------------------------------------------------
 * Frames (RFC 6455). Only the server side is implemented: text out, ping/pong,
 * and enough of the client side to answer a close and to stay in sync.
 * ------------------------------------------------------------------------- */
function ws_encode($payload, $opcode = 0x1)
{
    $length = strlen($payload);
    $header = chr(0x80 | $opcode);
    if ($length < 126) {
        $header .= chr($length);
    } elseif ($length < 65536) {
        $header .= chr(126) . pack('n', $length);
    } else {
        $header .= chr(127) . pack('J', $length);
    }
    return $header . $payload;
}

/**
 * Pull every complete frame out of a client's buffer.
 *
 * @return array{0:array<int,array{opcode:int,payload:string}>,1:string} frames, remaining buffer
 */
function ws_decode($buffer)
{
    $frames = array();
    while (strlen($buffer) >= 2) {
        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        $opcode = $first & 0x0f;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7f;
        $offset = 2;

        if ($length === 126) {
            if (strlen($buffer) < 4) { break; }
            $length = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) { break; }
            $length = unpack('J', substr($buffer, 2, 8))[1];
            $offset = 10;
        }
        // A client must mask. If it did not, the bytes are not a client frame; drop
        // the connection rather than guess (handled by the caller as a close).
        if (!$masked) { return array($frames, ''); }
        if (strlen($buffer) < $offset + 4 + $length) { break; }

        $mask = substr($buffer, $offset, 4);
        $payload = substr($buffer, $offset + 4, $length);
        $unmasked = '';
        for ($i = 0; $i < $length; $i++) {
            $unmasked .= $payload[$i] ^ $mask[$i % 4];
        }
        $frames[] = array('opcode' => $opcode, 'payload' => $unmasked);
        $buffer = substr($buffer, $offset + 4 + $length);
    }
    return array($frames, $buffer);
}

function ws_close_frame($code = 1000)
{
    return ws_encode(pack('n', $code), 0x8);
}

/* ---------------------------------------------------------------------------
 * Sampling. Both builders only read; neither writes a cache or a metric file.
 * ------------------------------------------------------------------------- */
function sample_snapshot()
{
    return System::collect();
}

function sample_metrics(array $snapshot)
{
    // This process lives for weeks; the metrics document is written by the request
    // handlers. Re-read it every tick, or the feed broadcasts the numbers the daemon
    // booted with.
    Metrics::reload();
    $summary = Metrics::summary();
    $inventory = \SatApi\Cache\Store::inventory(Repository::cacheKeys());

    $caches = array();
    $maintenance = isset($snapshot['checks']['maintenance']) && is_array($snapshot['checks']['maintenance'])
        ? $snapshot['checks']['maintenance']
        : array();
    foreach ($inventory as $name => $entry) {
        $ds = \SatApi\Data\DatasetStatus::state($name, $entry, $maintenance);
        $caches[] = array(
            'name' => (string) $name,
            'state' => $ds['state'],
            'class' => $ds['class'],
            'exists' => !empty($entry['exists']),
            'age_seconds' => isset($entry['age_seconds']) ? (int) $entry['age_seconds'] : 0,
            'ttl' => isset($entry['ttl']) ? (int) $entry['ttl'] : 0,
            'size' => isset($entry['size']) ? (int) $entry['size'] : 0,
        );
    }

    $endpoints = array();
    foreach ($summary['endpoints'] as $name => $bucket) {
        $endpoints[] = array(
            'name' => (string) $name,
            'requests' => (int) $bucket['requests'],
            'errors' => (int) $bucket['errors'],
            'avg_ms' => (float) $bucket['avg_ms'],
        );
    }
    usort($endpoints, static function ($a, $b) { return $b['requests'] <=> $a['requests']; });

    return array(
        'type' => 'metrics',
        't' => time(),
        'overall' => (string) $snapshot['overall'],
        'spacetrack' => \SatApi\Data\SpacetrackStatus::get(),
        'uptime_seconds' => (int) $summary['uptime_seconds'],
        'requests' => $summary['totals'],
        'endpoints' => array_slice($endpoints, 0, 8),
        'caches' => $caches,
        'upstream' => $summary['upstream'],
        'redis' => (string) $snapshot['checks']['redis'],
    );
}

/* ---------------------------------------------------------------------------
 * The loop.
 * ------------------------------------------------------------------------- */
while (!$stop) {
    $read = array($server);
    foreach ($clients as $client) {
        $read[] = $client['sock'];
    }
    $write = null;
    $except = null;

    $ready = @stream_select($read, $write, $except, 0, 200000);
    if ($ready === false) {
        // A signal interrupted the wait; loop round and check $stop.
        continue;
    }

    foreach ($read as $sock) {
        if ($sock === $server) {
            while (($conn = @stream_socket_accept($server, 0)) !== false) {
                if (count($clients) >= WS_MAX_CLIENTS) {
                    @fwrite($conn, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\n\r\n");
                    @fclose($conn);
                    continue;
                }
                stream_set_blocking($conn, false);
                $id = (int) $conn;
                $clients[$id] = array(
                    'sock' => $conn,
                    'handshaked' => false,
                    'buffer' => '',
                    'since' => microtime(true),
                    'pong' => microtime(true),
                    'pinged_at' => microtime(true),
                );
            }
            continue;
        }

        $id = (int) $sock;
        if (!isset($clients[$id])) { continue; }
        $chunk = @fread($sock, 8192);
        if ($chunk === '' || $chunk === false) {
            if (feof($sock)) {
                @fclose($sock);
                unset($clients[$id]);
            }
            continue;
        }
        $clients[$id]['buffer'] .= $chunk;

        /*
         * A client frame that never completes would otherwise grow this buffer for as
         * long as the client keeps sending, so the cap is what turns "a very large
         * frame" into a dropped connection instead of a memory problem. Nothing this
         * feed accepts is larger than a few hundred bytes.
         */
        if (strlen($clients[$id]['buffer']) > 65536) {
            @fwrite($sock, ws_close_frame(1009));
            @fclose($sock);
            unset($clients[$id]);
            continue;
        }

        if (!$clients[$id]['handshaked']) {
            $end = strpos($clients[$id]['buffer'], "\r\n\r\n");
            if ($end === false) {
                if (strlen($clients[$id]['buffer']) > 16384) {
                    @fclose($sock);
                    unset($clients[$id]);
                }
                continue;
            }
            $raw = substr($clients[$id]['buffer'], 0, $end);
            $clients[$id]['buffer'] = substr($clients[$id]['buffer'], $end + 4);

            $lines = explode("\r\n", $raw);
            $headers = array();
            foreach (array_slice($lines, 1) as $line) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
            }
            $key = isset($headers['sec-websocket-key']) ? $headers['sec-websocket-key'] : '';
            $origin = isset($headers['origin']) ? $headers['origin'] : '';
            $version = isset($headers['sec-websocket-version']) ? $headers['sec-websocket-version'] : '';

            if ($version !== '' && $version !== '13') {
                @fwrite($sock, "HTTP/1.1 426 Upgrade Required\r\nSec-WebSocket-Version: 13\r\nConnection: close\r\n\r\n");
                @fclose($sock);
                unset($clients[$id]);
                continue;
            }
            if ($key === '' || ($origin !== '' && !in_array($origin, $allowedOrigins, true))) {
                @fwrite($sock, "HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n");
                @fclose($sock);
                unset($clients[$id]);
                continue;
            }

            $accept = base64_encode(sha1($key . WS_GUID, true));
            @fwrite($sock,
                "HTTP/1.1 101 Switching Protocols\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . 'Sec-WebSocket-Accept: ' . $accept . "\r\n"
                . "\r\n");
            $clients[$id]['handshaked'] = true;
            $hello = json_encode(array(
                'type' => 'hello',
                'interval' => 1000,
                'snapshot_interval' => 10000,
                't' => time(),
            ));
            @fwrite($sock, ws_encode($hello));
            if (is_array($snapshot)) {
                @fwrite($sock, ws_encode(json_encode(array('type' => 'snapshot') + $snapshot)));
            }
            continue;
        }

        $clients[$id]['pong'] = microtime(true);
        list($frames, $rest) = ws_decode($clients[$id]['buffer']);
        $clients[$id]['buffer'] = $rest;
        $close = false;
        foreach ($frames as $frame) {
            if ($frame['opcode'] === 0x8) { $close = true; }
            elseif ($frame['opcode'] === 0x9) { @fwrite($sock, ws_encode($frame['payload'], 0xA)); }
            elseif ($frame['opcode'] === 0xA) { $clients[$id]['pong'] = microtime(true); }
            // text from the client is ignored: this is a broadcast-only feed.
        }
        if ($close) {
            @fwrite($sock, ws_close_frame());
            @fclose($sock);
            unset($clients[$id]);
        }
    }

    $now = microtime(true);

    if ($now >= $nextTick) {
        $nextTick = $now + 1.0;

        /*
         * A request-scoped process gets an empty Store memo by exiting; this one lives
         * for weeks, so it has to say so. Without this the feed reports the envelopes
         * it read at boot -- `stored_at` included -- and the board paints caches that
         * /v1/health reports fresh as stale, ageing further every second. See
         * Store::forget() for the measured numbers.
         */
        Store::forget();
        // /v1/health carries every maintenance state, and Maintenance caches them
        // per request exactly like Store does. A daemon that never forgets would
        // keep broadcasting the windows it saw at boot.
        Maintenance::forget();

        $freshSnapshot = false;
        if ($snapshot === null || $now >= $nextSnapshot) {
            $snapshot = sample_snapshot();
            $snapshotAt = $now;
            $nextSnapshot = $now + 10.0;
            $freshSnapshot = true;
        }

        $metrics = sample_metrics($snapshot);
        $metrics['snapshot_age'] = (int) round($now - $snapshotAt);
        $frame = ws_encode(json_encode($metrics));

        foreach ($clients as $id => $client) {
            if (!$client['handshaked']) { continue; }
            if ($now - $client['pong'] > WS_DEAD_AFTER) {
                @fclose($client['sock']);
                unset($clients[$id]);
                continue;
            }
            // A socket that never sends anything still has to be proven alive: the
            // browser answers a ping with a pong without any script involved.
            if ($now - $client['pinged_at'] >= WS_PING_EVERY) {
                @fwrite($client['sock'], ws_encode('', 0x9));
                $clients[$id]['pinged_at'] = $now;
            }
            if (@fwrite($client['sock'], $frame) === false) {
                @fclose($client['sock']);
                unset($clients[$id]);
            }
        }
        if ($freshSnapshot) {
            $snapFrame = ws_encode(json_encode(array('type' => 'snapshot') + $snapshot));
            foreach ($clients as $client) {
                if ($client['handshaked']) {
                    @fwrite($client['sock'], $snapFrame);
                }
            }
        }
    }
}

foreach ($clients as $client) {
    @fclose($client['sock']);
}
@fclose($server);
$log('stopped');
