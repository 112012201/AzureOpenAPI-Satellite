<?php

namespace SatApi\Http;

use SatApi\Config;
use SatApi\Logger;

/**
 * SpaceTrack client.
 *
 * Two properties of the real service shape this class, both measured rather than
 * assumed:
 *
 *   1. Login is rate limited far more aggressively than queries are. Several
 *      logins in quick succession produced 401s on data requests that had just
 *      succeeded, so the session is cached and reused until it nears expiry. Only
 *      a 401 or an expired cache triggers a new login.
 *   2. Session cookies live 7200s (their Set-Cookie Max-Age). The cached session
 *      is considered stale at `session_ttl` (5400s by default) to leave headroom
 *      for clock skew and a slow request.
 *
 * The class also enforces a minimum interval between logins across processes, so
 * a cache stampede cannot turn into a login storm.
 */
final class SpacetrackClient
{
    /** @var array<string,mixed> */
    private $options;

    /** @var string */
    private $sessionFile;

    /**
     * Where shared SpaceTrack state lives.
     *
     * A dedicated directory rather than the webroot data root, because these files
     * are written by BOTH the web process and the CLI/cron (which runs as root), and
     * a session file created by one must be readable by the other:
     *
     *   - the session file is 0644. A session cookie is a bearer credential, so 0600
     *     would be the instinct, but the whole point of sharing it is that the next
     *     process does not have to log in again -- and SpaceTrack rate-limits LOGINS
     *     far harder than queries. A root-owned 0600 file made the fallback provider
     *     unusable for PHP-FPM, which is exactly the "is this the only copy?" class of
     *     mistake. The file is inside data/, which nginx refuses.
     *   - the counter and stamp files are 0644 for the same reason.
     *
     * @return string
     */
    private function stateDir()
    {
        $dir = (string) Config::path('data/state');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // Match the webroot owner when we are root, so a cron-created file cannot lock
        // the web process out of its own state.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $owner = @fileowner((string) Config::path('data'));
            $group = @filegroup((string) Config::path('data'));
            if ($owner !== false && $owner > 0) {
                @chown($dir, $owner);
                if ($group !== false && $group > 0) {
                    @chgrp($dir, $group);
                }
            }
        }

        return $dir;
    }

    /**
     * When running as root, hand a state file to whoever owns the webroot data
     * directory.
     *
     * The cron job and the CLI run as root while PHP-FPM runs as www. Without this, a
     * session established by one is unreadable by the other and the fallback provider
     * silently stops working for the site -- which is exactly what happened: the
     * session file was root:root 0600, so every web-side SpaceTrack lookup missed the
     * shared session and fell back to a fresh login, which SpaceTrack rate-limits.
     */
    private function claimOwnership($path)
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @fileowner((string) Config::path('data'));
        $group = @filegroup((string) Config::path('data'));
        if ($owner !== false && $owner > 0) {
            @chown($path, $owner);
            if ($group !== false && $group > 0) {
                @chgrp($path, $group);
            }
        }
    }

    private function stateFile($name)
    {
        return $this->stateDir() . '/' . $name;
    }

    /**
     * @param array<string,mixed> $options
     */
    public function __construct(array $options = array())
    {
        $configured = Config::get('sources.spacetrack', array());
        $this->options = array_merge(is_array($configured) ? $configured : array(), $options);
        $this->sessionFile = $this->stateFile('spacetrack.session');
    }

    public function configured()
    {
        return !empty($this->options['enabled'])
            && (string) ($this->options['identity'] ?? '') !== ''
            && (string) ($this->options['password'] ?? '') !== '';
    }

    /**
     * Incremental GP query used when the combined id list is too long for one URL
     * (SpaceTrack answers 414 past roughly 4 KB). One request, CREATION_DATE
     * window, merged over the cached records by the caller.
     *
     * @return array{ok:bool,records:string,error:string,chunks:int,count:int,code:int}
     */
    public function gpIncrementalPath($days = 1, $format = '3le')
    {
        $days = max(0.01, min(30.0, (float) $days));
        $window = rtrim(rtrim(number_format($days, 3, '.', ''), '0'), '.');

        return 'class/gp/decay_date/null-val/CREATION_DATE/%3Enow-' . $window . '/format/' . $format;
    }

    public function incremental($days = 1, $format = '3le')
    {
        $res = $this->query($this->gpIncrementalPath($days, $format));
        $body = (string) $res['body'];
        $lines = $body === '' ? 0 : substr_count($body, "\n") + 1;

        return array(
            'ok'      => (int) $res['code'] === 200 && $body !== '',
            'records' => $body,
            'error'   => (int) $res['code'] === 200 ? 'empty body' : ('spacetrack HTTP ' . $res['code']),
            'chunks'  => 1,
            'count'   => (int) ceil($lines / 3),
            'code'    => (int) $res['code'],
        );
    }

    /**
     * One GP query for the given NORAD ids.
     *
     * ONE request, always. The previous implementation split the list into
     * `chunk_size` (30) chunks and issued one GP query per chunk, then slept 400ms
     * between them -- 3 requests for weather and 4 for amateur inside a single
     * fallback. Space-Track's policy is one gp query per hour, combined into a
     * single request, and they suspended this account for exactly that pattern.
     * If the list is too large for one URL, the answer is a snapshot or an
     * incremental CREATION_DATE query, never "ask again in a loop".
     *
     * @param string[] $noradIds
     * @return array{ok:bool,records:string,error:string,chunks:int,count:int,code:int}
     */
    public function tleForIds(array $noradIds, $format = '3le')
    {
        $ids = array();
        foreach ($noradIds as $id) {
            $id = trim((string) $id);
            if ($id !== '' && preg_match('/^[0-9]{1,9}$/', $id)) {
                $ids[$id] = true;
            }
        }
        $ids = array_keys($ids);
        if ($ids === array()) {
            return $this->failure('no valid NORAD ids');
        }
        if (!$this->configured()) {
            return $this->failure('spacetrack not configured');
        }

        // A single URL must stay inside what Space-Track accepts. Refuse rather
        // than silently chunking: the caller decides between a snapshot and a
        // different query, and the gate still counts this as the ONE query.
        $maxIds = max(1, (int) ($this->options['max_ids'] ?? 400));
        if (count($ids) > $maxIds) {
            return $this->failure(count($ids) . ' ids exceed the one-request limit (' . $maxIds . ')');
        }

        $res = $this->query($this->gpPath($ids, $format));
        if ($res['code'] !== 200) {
            Logger::warning('spacetrack_query_failed', array(
                'code' => $res['code'],
                'ids'  => count($ids),
                'error' => substr((string) $res['error'], 0, 160),
            ));

            return $this->failure('spacetrack HTTP ' . $res['code'], (int) $res['code']);
        }

        $body = trim((string) $res['body']);
        if ($body === '' || $body === '[]') {
            return $this->failure('spacetrack returned no records', 200);
        }

        return array(
            'ok'      => true,
            'records' => $body,
            'error'   => '',
            'chunks'  => 1,
            'count'   => preg_match_all('/^1 [0-9]{5}/m', $body),
            'code'    => 200,
        );
    }

    /**
     * @param string[] $ids
     * @param string   $format
     * @return string
     */
    public function gpPath(array $ids, $format = '3le')
    {
        return 'class/gp/NORAD_CAT_ID/' . implode(',', $ids) . '/format/' . $format;
    }

    /**
     * @return array{ok:bool,records:string,error:string,chunks:int,count:int,code:int}
     */
    private function failure($error, $code = 0)
    {
        return array('ok' => false, 'records' => '', 'error' => (string) $error, 'chunks' => 0, 'count' => 0, 'code' => (int) $code);
    }

    /**
     * Run one authenticated query. Re-establishes the session if needed.
     *
     * @return array{code:int,body:string,error:string}
     */
    private function query($path)
    {
        $cookie = $this->session(true);
        if ($cookie === null) {
            return array('code' => 0, 'body' => '', 'error' => 'login failed');
        }

        $url = rtrim((string) ($this->options['query_base'] ?? ''), '/') . '/' . ltrim($path, '/');
        $res = $this->curl($url, array(), $cookie);

        if ($res['code'] === 401) {
            // Retry once with a brand-new session; the caller decides whether the
            // second 401 is fatal.
            $this->forgetSession(true);
            $cookie = $this->session(true);
            if ($cookie !== null) {
                $res = $this->curl($url, array(), $cookie);
            }
        }

        return $res;
    }

    /**
     * Return a usable cookie string, logging in when the cache is unusable.
     *
     * @return string|null
     */
    private function session($allowLogin = true)
    {
        $cached = $this->readSession();
        if ($cached !== null) {
            return $cached['cookie'];
        }
        if (!$allowLogin) {
            return null;
        }

        // Cross-process guard: never log in more often than min_login_interval,
        // whatever the cache says. A stampede must not become a login storm.
        $stampFile = $this->stateFile('spacetrack.login.stamp');
        $minInterval = max(0, (int) ($this->options['min_login_interval'] ?? 300));
        $last = is_file($stampFile) ? (int) @file_get_contents($stampFile) : 0;
        if ($last > 0 && (time() - $last) < $minInterval) {
            // Somebody logged in recently. Re-read the cache once in case they
            // have already written a fresh session.
            $again = $this->readSession();
            if ($again !== null) {
                return $again['cookie'];
            }
            Logger::warning('spacetrack_login_throttled', array('since_last' => time() - $last));
            return null;
        }
        @file_put_contents($stampFile, (string) time(), LOCK_EX);
        @chmod($stampFile, 0644);
        $this->claimOwnership($stampFile);

        $identity = (string) $this->options['identity'];
        $password = (string) $this->options['password'];
        $res = $this->curl(
            (string) ($this->options['login_url'] ?? 'https://www.space-track.org/ajaxauth/login'),
            array(
                'identity' => $identity,
                'password' => $password,
            ),
            null
        );

        if ($res['code'] !== 200) {
            Logger::warning('spacetrack_login_failed', array('code' => $res['code']));

            return null;
        }

        $cookie = $this->cookieHeader($res['rawHeaders']);
        if ($cookie === '') {
            Logger::warning('spacetrack_login_no_cookie', array('code' => $res['code']));

            return null;
        }

        $this->writeSession($cookie);
        Logger::info('spacetrack_session_established', array('cookie_bytes' => strlen($cookie)));

        return $cookie;
    }

    /**
     * @return array{cookie:string,expires:int}|null
     */
    private function readSession()
    {
        if (!is_file($this->sessionFile)) {
            return null;
        }
        $raw = @file_get_contents($this->sessionFile);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['cookie'], $data['expires'])) {
            return null;
        }
        if ((int) $data['expires'] <= time()) {
            return null;
        }

        return array('cookie' => (string) $data['cookie'], 'expires' => (int) $data['expires']);
    }

    private function writeSession($cookie)
    {
        $ttl = max(300, (int) ($this->options['session_ttl'] ?? 5400));
        $payload = json_encode(array('cookie' => $cookie, 'expires' => time() + $ttl));
        $dir = dirname($this->sessionFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $tmp = $this->sessionFile . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            // 0644 on purpose: see stateDir(). The session must survive the handoff
            // between the root-owned CLI and the www-owned web process.
            @chmod($tmp, 0644);
            $this->claimOwnership($tmp);
            @rename($tmp, $this->sessionFile);
            $this->claimOwnership($this->sessionFile);
        }
    }

    public function forgetSession($alsoStamp = false)
    {
        @unlink($this->sessionFile);
        if ($alsoStamp) {
            // Clearing the stamp lets the retry path log in immediately; the
            // caller only reaches here after a 401, which is evidence the cached
            // session really is dead.
            @unlink($this->stateFile('spacetrack.login.stamp'));
        }
    }

    /**
     * @param array<string,string>|null $cookieJar
     * @return array{code:int,body:string,error:string,rawHeaders:string}
     */
    private function curl($url, array $post, $cookie)
    {
        $ch = curl_init($url);
        $timeout = max(5, (int) ($this->options['timeout'] ?? 60));
        $headers = array(
            'Accept: application/json, text/plain, */*',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        );
        if ($post !== array()) {
            $headers[] = 'Content-Type: application/json';
        }
        $opts = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => (bool) Config::get('http.verify_tls', true),
            CURLOPT_SSL_VERIFYHOST => (bool) Config::get('http.verify_tls', true) ? 2 : 0,
            CURLOPT_ENCODING => '',
        );
        if ($cookie !== null && $cookie !== '') {
            $opts[CURLOPT_COOKIE] = $cookie;
        }
        if ($post !== array()) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($post);
        }
        curl_setopt_array($ch, $opts);

        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $err = (string) curl_error($ch);
        curl_close($ch);

        return array(
            'code'       => $code,
            'body'       => substr($raw, $headerSize),
            'rawHeaders' => substr($raw, 0, $headerSize),
            'error'      => $err,
        );
    }

    /**
     * Build a Cookie header from raw response headers. SpaceTrack's session
     * cookie is named `chocolatechip`; other names are carried through too so a
     * server-side rename does not silently break authentication.
     */
    private function cookieHeader($rawHeaders)
    {
        $pairs = array();
        foreach (preg_split('/\r\n|\r|\n/', (string) $rawHeaders) as $line) {
            if (stripos($line, 'set-cookie:') !== 0) {
                continue;
            }
            $value = trim(substr($line, strlen('set-cookie:')));
            $semi = strpos($value, ';');
            $pair = $semi === false ? $value : substr($value, 0, $semi);
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            $name = trim(substr($pair, 0, $eq));
            $val = trim(substr($pair, $eq + 1));
            if ($name === '' || $val === '') {
                continue;
            }
            $pairs[$name] = $val;
        }
        $out = array();
        foreach ($pairs as $name => $value) {
            $out[] = $name . '=' . $value;
        }

        return implode('; ', $out);
    }
}
