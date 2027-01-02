<?php

namespace SatApi\Api\Endpoints;

use SatApi\Cache\Store;
use SatApi\Config;
use SatApi\Data\DatasetStatus;
use SatApi\Data\SpacetrackStatus;
use SatApi\Support\CdnStats;

/**
 * Live status board.
 *
 * WHAT THIS PAGE IS
 *   The answer to one question — is the feed up, and how stale is it — for someone
 *   who is about to trust the API with their orbit tooling. It is not a dashboard
 *   for the operator; the JSON behind it (/v1/health) is where the detail lives.
 *
 * WHY IT LOOKS LIKE THIS
 *   It used to be a grid of rounded cards with shadows and tracked-out uppercase
 *   labels: the default shape of a status page, which read as a different product
 *   from the site it reports on. It now borrows the site's own language — square
 *   panels, hairline rules, one accent — and is served from the same stylesheets as
 *   every other page, so the board cannot drift away from the rest of the site.
 *
 * WHY IT IS LIVE
 *   A status page that has to be reloaded to be believed is a screenshot. The board
 *   opens bin/ws-server.php over WebSocket and repaints every second: counters, cache
 *   ages, per-source latencies, and a 60-second request pulse drawn as it happens.
 *   The server sends the full health document every tenth second; between those the
 *   cheap aggregate carries the last verdict forward, so the page never invents one.
 *
 *   If the socket cannot be opened the board polls /v1/health every five seconds and
 *   says so — a degraded transport is visible, not silent.
 *
 * The rendered HTML is the first frame: everything below is already correct without
 * JavaScript, which is also what a crawler, a monitor or a text browser sees.
 */
final class StatusPage
{
    /**
     * @param array $health
     * @param mixed $request
     * @return string
     */
    public static function render(array $health, $request = null)
    {
        $version = htmlspecialchars((string) Config::get('service.version', ''), ENT_QUOTES, 'UTF-8');
        $service = htmlspecialchars((string) Config::get('service.name', 'HAM Service Network (Satellite)'), ENT_QUOTES, 'UTF-8');
        $overall = (string) $health['overall'];
        $verdict = $overall === 'ok' ? 'operational' : ($overall === 'degraded' ? 'degraded' : 'outage');
        $clarity = $overall === 'ok' ? 'ok' : ($overall === 'degraded' ? 'warn' : 'bad');
        $checked = htmlspecialchars((string) $health['timestamp'], ENT_QUOTES, 'UTF-8');
        $uptime = self::duration((int) $health['uptime_seconds']);
        $redis = htmlspecialchars((string) $health['checks']['redis'], ENT_QUOTES, 'UTF-8');
        $totals = $health['metrics']['totals'];

        $requests = number_format((int) $totals['requests']);
        $errors = number_format((int) $totals['errors']);
        $avgMs = htmlspecialchars((string) $totals['avg_ms'], ENT_QUOTES, 'UTF-8');
        $bytes = self::bytes((int) $totals['bytes']);

        /*
         * SpaceTrack is a fallback provider, but it belongs in the same table as
         * the datasets it replaces: same Size/Age/TTL columns, a different state
         * vocabulary (IDLE / ALREADY / REPLACE) and a vendor column that says who
         * it is standing in for. Keeping it outside the table made it look like a
         * different kind of thing, which it is not -- it is a cache entry with a
         * gate in front of it.
         */
        $st = SpacetrackStatus::get();
        $stState = $st['state'];
        $stClass = $st['class'];
        $stFresh = $st['fresh'];
        $stReplaceText = $st['vendor'];
        $stSize = $st['size'];
        $stAge = $st['age_seconds'];
        $stTtl = $st['ttl'];

        $cacheRows = '';
        foreach ($health['checks']['cache_files'] as $name => $entry) {
            $exists = !empty($entry['exists']);
            $ds = DatasetStatus::state($name, $entry, $health['checks']['maintenance']);
            $stateClass = $ds['class'];
            $stateText = $ds['state'];
            $ttl = $exists && !empty($entry['ttl']) ? (int) $entry['ttl'] : 0;
            $age = $exists ? (int) $entry['age_seconds'] : 0;
            $pct = $ttl > 0 ? max(0, min(100, (int) round(100 - ($age / $ttl) * 100))) : 0;
            $safeName = htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8');
            $cacheRows .= '<tr class="row row--' . $stateClass . '" data-cache="' . $safeName . '">'
                . '<td class="row__name"><code>' . $safeName . '</code></td>'
                . '<td data-col="state"><span class="st st--' . $stateClass . '">' . $stateText . '</span></td>'
                . '<td class="num" data-col="size">' . ($exists ? self::bytes((int) $entry['size']) : '—') . '</td>'
                . '<td class="num" data-col="age">' . ($exists ? htmlspecialchars((string) $entry['age_human'], ENT_QUOTES, 'UTF-8') : '—') . '</td>'
                . '<td class="num" data-col="ttl">' . ($ttl > 0 ? $ttl . 's' : '—') . '</td>'
                . '<td class="row__bar" data-col="bar"><span style="width:' . $pct . '%"></span></td>'
                . '</tr>';
        }

        $cacheRows .= '<tr class="row row--' . ($stFresh ? 'fresh' : 'stale') . '" data-cache="spacetrack">'
            . '<td class="row__name"><code>spacetrack</code></td>'
            . '<td data-col="state"><span class="st st--' . $stClass . '">' . $stState . '</span></td>'
            . '<td class="num" data-col="size">' . ($stFresh ? self::bytes($stSize) : '—') . '</td>'
            . '<td class="num" data-col="age">' . ($stFresh ? Store::humanAge($stAge) : '—') . '</td>'
            . '<td class="num" data-col="ttl">' . ($stFresh ? $stTtl . 's' : '—') . '</td>'
            . '<td class="muted small" data-col="vendor">' . htmlspecialchars($stReplaceText, ENT_QUOTES, 'UTF-8') . '</td>'
            . '</tr>';

        $cdnSnapshot = CdnStats::snapshot();
        $cdnNodes = (isset($cdnSnapshot['nodes']) && is_array($cdnSnapshot['nodes'])) ? $cdnSnapshot['nodes'] : array();
        $cdnFwd = (isset($cdnSnapshot['forwarding']) && is_array($cdnSnapshot['forwarding'])) ? $cdnSnapshot['forwarding'] : array();
        $cdnTotal = (isset($cdnSnapshot['total']) && is_array($cdnSnapshot['total'])) ? $cdnSnapshot['total'] : array();
        $cdnFwdMode = isset($cdnFwd['mode']) ? (string) $cdnFwd['mode'] : 'unknown';
        $cdnFwdLabel = isset($cdnFwd['label']) ? (string) $cdnFwd['label'] : '—';
        $cdnFwdDown = (!empty($cdnFwd['down_nodes']) && is_array($cdnFwd['down_nodes']))
            ? htmlspecialchars(implode(', ', $cdnFwd['down_nodes']), ENT_QUOTES, 'UTF-8')
            : '';

        $nodeBytes = static function ($value) {
            return $value === null ? '—' : self::bytes((int) $value);
        };
        $nodeRows = '';
        foreach ($cdnNodes as $node) {
            $nid = isset($node['id']) ? (string) $node['id'] : '';
            $online = array_key_exists('online', $node) ? $node['online'] : null;
            $stateClass = $online === true ? 'on' : ($online === false ? 'off' : 'unknown');
            $stateText = $online === true ? 'ONLINE' : ($online === false ? 'OFFLINE' : 'UNKNOWN');
            $source = isset($node['source']) ? (string) $node['source'] : '';
            $nodeRows .= '<tr data-node-row="' . htmlspecialchars($nid, ENT_QUOTES, 'UTF-8') . '">'
                . '<td class="row__name"><span class="node-state node-state--' . $stateClass . '"></span>'
                . htmlspecialchars((string) (isset($node['name']) ? $node['name'] : $nid), ENT_QUOTES, 'UTF-8')
                . '<span class="node-host">' . htmlspecialchars((string) (isset($node['host']) ? $node['host'] : ''), ENT_QUOTES, 'UTF-8') . '</span></td>'
                . '<td>' . $stateText . '</td>'
                . '<td class="num" data-node-latency="' . htmlspecialchars($nid, ENT_QUOTES, 'UTF-8') . '">—</td>'
                . '<td class="num">' . ($node['requests'] === null ? '—' : number_format((int) $node['requests'])) . '</td>'
                . '<td class="num">' . $nodeBytes(isset($node['in_bytes']) ? $node['in_bytes'] : null) . '</td>'
                . '<td class="num">' . $nodeBytes(isset($node['out_bytes']) ? $node['out_bytes'] : null) . '</td>'
                . '<td class="muted small">' . htmlspecialchars($source, ENT_QUOTES, 'UTF-8') . '</td>'
                . '</tr>';
        }
        if ($nodeRows === '') {
            $nodeRows = '<tr><td colspan="7" class="muted">No nodes are registered.</td></tr>';
        }
        $nodeRows .= '<tr class="node-total" data-node-total><td class="row__name">Total</td><td></td><td></td><td></td>'
            . '<td class="num">' . $nodeBytes(isset($cdnTotal['in_bytes']) ? $cdnTotal['in_bytes'] : null) . '</td>'
            . '<td class="num">' . $nodeBytes(isset($cdnTotal['out_bytes']) ? $cdnTotal['out_bytes'] : null) . '</td>'
            . '<td></td></tr>';

        $nodesSection = '<section class="section" id="nodes">'
            . '<div class="section__head"><h2>Nodes</h2><span>forwarding state, latency, in/out traffic</span></div>'
            . '<div class="fwdline" data-mode="' . htmlspecialchars($cdnFwdMode, ENT_QUOTES, 'UTF-8') . '">'
            . '<span class="muted">Forwarding</span> <strong data-forwarding-mode>' . htmlspecialchars($cdnFwdLabel, ENT_QUOTES, 'UTF-8') . '</strong>'
            . ($cdnFwdDown !== '' ? ' <span class="fwdline__down">down: ' . $cdnFwdDown . '</span>' : '')
            . '</div>'
            . '<table class="node-table"><thead><tr><th>Node</th><th>State</th><th>Latency</th><th>Requests</th><th>Inbound</th><th>Outbound</th><th>Source</th></tr></thead>'
            . '<tbody>' . $nodeRows . '</tbody></table></section>';

        $maintenanceRows = '';
        foreach ($health['checks']['maintenance'] as $id => $state) {
            $on = !empty($state['enabled']);
            $safeId = htmlspecialchars((string) $id, ENT_QUOTES, 'UTF-8');
            $maintenanceRows .= '<tr data-maint="' . $safeId . '">'
                . '<td class="row__name"><code>' . $safeId . '</code></td>'
                . '<td data-col="state"><span class="st st--' . ($on ? 'stale' : 'fresh') . '">'
                . strtoupper($on ? 'paused' : 'live') . '</span></td>'
                . '<td class="muted" data-col="msg">' . ($on ? htmlspecialchars((string) $state['message'], ENT_QUOTES, 'UTF-8') : '—') . '</td>'
                . '<td class="num muted">' . htmlspecialchars((string) $state['source'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '</tr>';
        }
        if ($maintenanceRows === '') {
            $maintenanceRows = '<tr><td colspan="4" class="muted">No switches are registered.</td></tr>';
        }

        $upstreamRows = '';
        foreach ($health['metrics']['upstream'] as $source => $stats) {
            $safeSource = htmlspecialchars((string) $source, ENT_QUOTES, 'UTF-8');
            $errorAt = (int) (isset($stats['last_error_at']) ? $stats['last_error_at'] : (isset($stats['last_fail_at']) ? $stats['last_fail_at'] : 0));
            $getAt = (int) (isset($stats['last_get_at']) ? $stats['last_get_at'] : (isset($stats['last_ok_at']) ? $stats['last_ok_at'] : 0));
            $upstreamRows .= '<tr data-up="' . $safeSource . '">'
                . '<td class="row__name"><code>' . $safeSource . '</code></td>'
                . '<td class="num" data-col="ok">' . (int) $stats['ok'] . '</td>'
                . '<td class="num" data-col="fail">' . (int) $stats['fail'] . '</td>'
                . '<td class="num" data-col="ms">' . (int) $stats['last_ms'] . ' ms</td>'
                . '<td class="num muted small" data-col="gettime">' . ($getAt > 0 ? gmdate('Y-m-d H:i:s', $getAt) . ' UTC' : '—') . '</td>'
                . '<td class="num muted small" data-col="errtime">' . ($errorAt > 0 ? gmdate('Y-m-d H:i:s', $errorAt) . ' UTC' : '—') . '</td>'
                . '<td class="muted small" data-col="err">' . htmlspecialchars((string) $stats['last_error'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '</tr>';
        }
        if ($upstreamRows === '') {
            $upstreamRows = '<tr><td colspan="7" class="muted">No upstream activity recorded yet.</td></tr>';
        }

        $endpointRows = '';
        foreach ($health['metrics']['endpoints'] as $endpoint => $stats) {
            $safeEndpoint = htmlspecialchars((string) $endpoint, ENT_QUOTES, 'UTF-8');
            $endpointRows .= '<tr data-ep="' . $safeEndpoint . '">'
                . '<td class="row__name"><code>' . $safeEndpoint . '</code></td>'
                . '<td class="num" data-col="req">' . (int) $stats['requests'] . '</td>'
                . '<td class="num" data-col="err">' . (int) $stats['errors'] . '</td>'
                . '<td class="num" data-col="avg">' . htmlspecialchars((string) $stats['avg_ms'], ENT_QUOTES, 'UTF-8') . ' ms</td>'
                . '</tr>';
        }
        if ($endpointRows === '') {
            $endpointRows = '<tr><td colspan="4" class="muted">No requests recorded yet.</td></tr>';
        }

        // The board is served from PHP, so its stylesheets and its socket address are
        // decisions of this class rather than of the page.
        $css = '';
        foreach (array('tokens', 'app', 'md3', 'metro') as $sheet) {
            $css .= '<link rel="stylesheet" href="/assets/' . $sheet . '.css'
                . \SatApi\HomePage::assetQueryFor($sheet . '.css') . '">' . "\n";
        }
        $wsUrl = (string) Config::get('service.ws_url', '');
        $wsAttr = $wsUrl !== '' ? htmlspecialchars($wsUrl, ENT_QUOTES, 'UTF-8') : '';

        $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>%TITLE%</title>
%CSS%
<script>(function(){try{var c=window.localStorage.getItem("satapi-theme");if(c==="light"||c==="dark"){document.documentElement.setAttribute("data-theme",c);}}catch(e){}})();</script>
<style>
/* The board's own layer. Everything it needs beyond this comes from the site's
   stylesheets: colour roles, the square/hairline language, the header rhythm. */
.board { max-width: 1120px; margin: 0 auto; padding: 0 var(--gutter) 72px; }
.board__head {
  display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
  padding: 14px 0; border-bottom: 1px solid var(--line); margin-bottom: 0;
}
body[data-page="status"] .board__brand { display: inline-flex; align-items: center; gap: 10px; color: var(--fg); font-weight: 700; letter-spacing: -0.01em; text-decoration: none; margin-right: auto; }
.board__brand svg { display: block; }
.board__links { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
body[data-page="status"] .board__links a { font-size: 0.85rem; padding: 5px 10px; border: 1px solid var(--line); color: var(--fg-muted); text-decoration: none; }
body[data-page="status"] .board__links a:hover { color: var(--primary); border-color: currentColor; }

/* The verdict block is the page's one loud element: a single word, at scale, with
   the figure that qualifies it right next to it. */
.verdict { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1.7fr); gap: 0; border-bottom: 1px solid var(--line); }
.verdict__state { padding: 34px 0 30px; display: flex; flex-direction: column; gap: 10px; }
.verdict__word { display: flex; align-items: baseline; gap: 12px; font-size: clamp(1.9rem, 1.2rem + 2.2vw, 3rem); font-weight: 700; line-height: 1; letter-spacing: -0.02em; }
.verdict__dot { width: 0.42em; height: 0.42em; background: var(--ok); display: inline-block; flex: none; transform: translateY(-0.12em); }
.verdict--warn .verdict__dot, .verdict--warn .verdict__word { color: var(--warn); background: var(--warn); }
.verdict--bad .verdict__dot, .verdict--bad .verdict__word { color: var(--bad); background: var(--bad); }
.verdict--warn .verdict__word, .verdict--bad .verdict__word { background: none; }
.verdict__meta { color: var(--fg-muted); font-size: 0.9rem; display: flex; gap: 18px; flex-wrap: wrap; }
.verdict__meta b { color: var(--fg); font-weight: 600; font-variant-numeric: tabular-nums; }

.counters { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); border-left: 1px solid var(--line); }
.count { padding: 22px 0 22px 22px; border-bottom: 1px solid var(--line); }
.count:last-child, .count:nth-last-child(-n+2) { border-bottom: 0; }
.count__label { font-size: 0.78rem; color: var(--fg-muted); }
.count__value { font-size: 1.45rem; font-weight: 600; font-variant-numeric: tabular-nums; letter-spacing: -0.01em; margin-top: 4px; }
.count__value small { font-size: 0.7em; font-weight: 500; color: var(--fg-muted); }

.pulse { display: block; width: 100%; height: 46px; border-bottom: 1px solid var(--line); }
.pulse polyline { fill: none; stroke: var(--primary); stroke-width: 1.5; vector-effect: non-scaling-stroke; }
.pulse line { stroke: var(--line); stroke-width: 1; }

.section { padding-top: 26px; }
.section__head { display: flex; align-items: baseline; gap: 12px; margin-bottom: 10px; }
body[data-page="status"] .section__head h2 { margin: 0; font-size: 0.95rem; font-weight: 600; letter-spacing: 0.01em; }
.section__head span { color: var(--fg-muted); font-size: 0.8rem; }
.section__head::after { content: ""; flex: 1 1 auto; height: 1px; background: var(--line); align-self: center; }

body[data-page="status"] table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
body[data-page="status"] th { text-align: left; font-weight: 500; font-size: 0.76rem; color: var(--fg-muted); padding: 6px 10px 6px 0; border-bottom: 1px solid var(--line); }
body[data-page="status"] td { padding: 9px 10px 9px 0; border-bottom: 1px solid color-mix(in srgb, var(--line) 60%, transparent); }
body[data-page="status"] tr:last-child td { border-bottom: 0; }
.num { font-variant-numeric: tabular-nums; white-space: nowrap; }
.muted { color: var(--fg-muted); }
.small { font-size: 0.82rem; }
.row__name { white-space: nowrap; }
.row__name code { font-size: 0.85em; }
.row__bar { width: 132px; }
.row__bar span { display: block; height: 4px; background: var(--ok); min-width: 0; transition: width 600ms linear; }
.row--stale .row__bar span { background: var(--warn); }
.row--missing .row__bar span { background: var(--bad); }
.st { font-size: 0.76rem; padding: 1px 7px; border: 1px solid currentColor; }
.st--fresh { color: var(--ok); }
.st--stale { color: var(--warn); }
.st--missing { color: var(--bad); }
.st--idle { color: var(--fg-muted); }
.st--prepare { color: var(--ok); }
.st--replace { color: var(--warn); }
.st--paused { color: var(--warn); }
.st--error { color: var(--bad); }

.foot { margin-top: 34px; padding-top: 12px; border-top: 1px solid var(--line); color: var(--fg-muted); font-size: 0.82rem; display: flex; gap: 16px; flex-wrap: wrap; justify-content: space-between; }
body[data-page="status"] .foot a { color: var(--primary); }

/* The feed indicator is also the transport's confession: it says "1s" only while
   messages are actually arriving. */
.live { display: inline-flex; align-items: center; gap: 7px; font-size: 0.8rem; color: var(--fg-muted); }
.live__dot { width: 7px; height: 7px; background: var(--primary); display: inline-block; }
.live[data-mode="poll"] .live__dot { background: var(--warn); }
.live[data-mode="off"] .live__dot { background: var(--bad); }
.live--beat .live__dot { animation: live-beat 420ms ease-out; }
@keyframes live-beat { 0% { transform: scale(1); } 40% { transform: scale(2.1); } 100% { transform: scale(1); } }
@media (prefers-reduced-motion: reduce) { .live--beat .live__dot { animation: none; } }

@media (max-width: 900px) {
  .verdict { grid-template-columns: minmax(0, 1fr); }
  .counters { grid-template-columns: repeat(2, minmax(0, 1fr)); border-left: 0; border-top: 1px solid var(--line); }
  .count { padding-left: 0; }
}

/* Node forwarding table */
.fwdline {
  display: flex; align-items: center; flex-wrap: wrap; gap: 6px 10px;
  margin: 0 0 10px; padding: 8px 10px;
  border-left: 3px solid var(--ok); background: var(--bg-sunken);
  font-size: 0.82rem;
}
.fwdline[data-mode="downgrade"] { border-left-color: var(--warn); }
.fwdline[data-mode="detach"] { border-left-color: var(--bad); }
.fwdline[data-mode="unknown"] { border-left-color: var(--fg-muted); }
.fwdline__down { color: var(--bad); }
.node-state {
  display: inline-block; width: 8px; height: 8px; margin-right: 6px;
  background: var(--fg-muted); vertical-align: 0.05em;
}
.node-state--on { background: var(--ok); }
.node-state--off { background: var(--bad); }
.node-host { display: block; color: var(--fg-muted); font-family: var(--font-mono); font-size: 0.72rem; }
.node-table td.num { font-variant-numeric: tabular-nums; white-space: nowrap; }
.node-table td[data-node-latency] { font-family: var(--font-mono); min-width: 60px; }
.node-table tr.node-total td { font-weight: 600; border-top: 1px solid var(--line); }

/* Six columns do not compress into a phone; give them a floor and let the section
   scroll instead of breaking names and timestamps mid-word. */
@media (max-width: 720px) {
  body[data-page="status"] .section { overflow-x: auto; }
  body[data-page="status"] table { min-width: 820px; }
}
</style>
</head>
<body class="metro" data-page="status" data-ws="%WS%">
<main class="board">
  <header class="board__head">
    <a class="board__brand" href="/">
      <svg viewBox="0 0 64 64" width="30" height="30" aria-hidden="true" focusable="false">
        <path class="logo__tile" d="M20 3H61V44L44 61H3V20Z"></path>
        <path class="logo__arc" d="M12 50C22 34 34 24 50 16"></path>
        <circle class="logo__sat" cx="50" cy="16" r="6.8"></circle>
      </svg>
      <span>%SERVICE%</span>
    </a>
    <span class="live" data-live-state data-mode="connecting" title="Feed status">
      <span class="live__dot"></span><span data-live-label>connecting…</span>
    </span>
    <nav class="board__links">
      <a href="/v1/health">JSON</a>
      <a href="/docs.html">API docs</a>
      <a href="/openapi.yaml">OpenAPI</a>
    </nav>
  </header>

  <section class="verdict %CLARITY_CLASS%">
    <div class="verdict__state">
      <div class="verdict__word"><span class="verdict__dot"></span><span data-live="verdict">%VERDICT%</span></div>
      <div class="verdict__meta">
        <span>uptime <b data-live="uptime">%UPTIME%</b></span>
        <span>version <b>v%VERSION%</b></span>
        <span>redis <b data-live="redis">%REDIS%</b></span>
      </div>
      <div class="verdict__meta"><span>checked <b data-live="checked">%CHECKED%</b></span></div>
    </div>
    <div class="counters">
      <div class="count"><div class="count__label">Requests</div><div class="count__value" data-live="requests">%REQUESTS%</div></div>
      <div class="count"><div class="count__label">Errors</div><div class="count__value" data-live="errors">%ERRORS%</div></div>
      <div class="count"><div class="count__label">Average latency</div><div class="count__value"><span data-live="avg_ms">%AVGMS%</span><small> ms</small></div></div>
      <div class="count"><div class="count__label">Served</div><div class="count__value" data-live="bytes">%BYTES%</div></div>
    </div>
  </section>

  %NODES_SECTION%

  <svg class="pulse" viewBox="0 0 240 46" preserveAspectRatio="none" aria-hidden="true">
    <line x1="0" y1="45" x2="240" y2="45"></line>
    <polyline data-live="pulse" points=""></polyline>
  </svg>

  <section class="section">
    <div class="section__head"><h2>Data freshness</h2><span>age against the dataset's own TTL</span></div>
    <table>
      <thead><tr><th>Dataset</th><th>State</th><th>Size</th><th>Age</th><th>TTL</th><th>Remaining / Replace vendor</th></tr></thead>
      <tbody>%CACHE_ROWS%</tbody>
    </table>
  </section>

  <section class="section">
    <div class="section__head"><h2>Endpoint traffic</h2><span>since the process started</span></div>
    <table>
      <thead><tr><th>Endpoint</th><th>Requests</th><th>Errors</th><th>Avg</th></tr></thead>
      <tbody>%ENDPOINT_ROWS%</tbody>
    </table>
  </section>

  <section class="section">
    <div class="section__head"><h2>Upstream providers</h2><span>last observed call</span></div>
    <table>
      <thead><tr><th>Source</th><th>OK</th><th>Failed</th><th>Last call</th><th>Last get time</th><th>Last error time</th><th>Last error</th></tr></thead>
      <tbody>%UPSTREAM_ROWS%</tbody>
    </table>
  </section>

  <section class="section">
    <div class="section__head"><h2>Maintenance switches</h2><span>per endpoint</span></div>
    <table>
      <thead><tr><th>Endpoint</th><th>State</th><th>Message</th><th>Set by</th></tr></thead>
      <tbody>%MAINT_ROWS%</tbody>
    </table>
  </section>

  <footer class="foot">
    <span>Sources: CelesTrak / AMSAT / SatNOGS DB</span>
    <span><a href="https://github.com/hamservice/AzureOpenAPI-Satellite" rel="noopener noreferrer">GitHub</a> · Contributions welcome</span>
    <span><a href="/v1/meta">/v1/meta</a> · <a href="/v1/health/ready">readiness</a> · <a href="/v1/health/live">liveness</a></span>
  </footer>
</main>

<script>window.__SATAPI_BOOT__ = %NODE_BOOT%;</script>
<script src="/assets/nodes.js%NODES_JS_Q%"></script>
<script>
(function () {
  var body = document.body;
  var wsUrl = body.getAttribute('data-ws') || '';
  var stateEl = document.querySelector('[data-live-state]');
  var labelEl = document.querySelector('[data-live-label]');
  var pulseEl = document.querySelector('[data-live="pulse"]');
  var history = [];
  var lastTotal = null;
  var socket = null;
  var failures = 0;
  var pollTimer = null;

  function q(name) { return document.querySelector('[data-live="' + name + '"]'); }
  function set(name, value) { var el = q(name); if (el && value !== null && value !== undefined) { el.textContent = value; } }
  function nf(n) { return Number(n || 0).toLocaleString('en-US'); }
  function dur(s) {
    s = Math.max(0, Math.floor(s || 0));
    if (s < 60) { return s + 's'; }
    if (s < 3600) { return Math.floor(s / 60) + 'm'; }
    if (s < 86400) { return Math.floor(s / 3600) + 'h ' + Math.floor((s % 3600) / 60) + 'm'; }
    return Math.floor(s / 86400) + 'd ' + Math.floor((s % 86400) / 3600) + 'h';
  }
  function bytes(b) {
    b = Number(b || 0);
    if (b < 1048576) { return (b / 1024).toFixed(1) + ' KB'; }
    if (b < 1073741824) { return (b / 1048576).toFixed(1) + ' MB'; }
    return (b / 1073741824).toFixed(2) + ' GB';
  }

  function beat() {
    if (!stateEl) { return; }
    stateEl.classList.remove('live--beat');
    // force the animation to restart without a timer per message
    void stateEl.offsetWidth;
    stateEl.classList.add('live--beat');
  }

  function mode(name, text) {
    if (stateEl) { stateEl.setAttribute('data-mode', name); }
    if (labelEl) { labelEl.textContent = text; }
  }

  /* The strip is the only place the page shows a RATE rather than a total: the
     difference between two totals is what "live" actually looks like. */
  function pushPulse(total) {
    var delta = lastTotal === null ? 0 : Math.max(0, total - lastTotal);
    lastTotal = total;
    history.push(delta);
    while (history.length > 60) { history.shift(); }
    if (!pulseEl) { return; }
    var max = Math.max.apply(null, history.concat([1]));
    var step = 240 / 59;
    var points = [];
    for (var i = 0; i < history.length; i++) {
      var x = i * step;
      var y = 45 - (history[i] / max) * 40;
      points.push(x.toFixed(1) + ',' + y.toFixed(1));
    }
    pulseEl.setAttribute('points', points.join(' '));
  }

  function paintVerdict(overall) {
    var word = overall === 'ok' ? 'operational' : (overall === 'degraded' ? 'degraded' : 'outage');
    set('verdict', word);
    var block = document.querySelector('.verdict');
    if (block) {
      block.className = 'verdict' + (overall === 'ok' ? '' : (overall === 'degraded' ? ' verdict--warn' : ' verdict--bad'));
    }
  }

  function paintCaches(list) {
    for (var i = 0; i < list.length; i++) {
      var c = list[i];
      var row = document.querySelector('[data-cache="' + c.name + '"]');
      if (!row) { continue; }
      var cls = c.class || String(c.state || 'missing').toLowerCase();
      row.className = 'row row--' + cls;
      var state = row.querySelector('[data-col="state"]');
      if (state) { state.innerHTML = '<span class="st st--' + cls + '">' + c.state + '</span>'; }
      var age = row.querySelector('[data-col="age"]');
      if (age) { age.textContent = (c.exists === false || c.state === 'MISSING') ? '—' : dur(c.age_seconds); }
      var size = row.querySelector('[data-col="size"]');
      if (size) { size.textContent = c.exists === false ? '—' : bytes(c.size); }
      var ttl = row.querySelector('[data-col="ttl"]');
      if (ttl) { ttl.textContent = c.exists === false || !(c.ttl > 0) ? '—' : c.ttl + 's'; }
      var bar = row.querySelector('[data-col="bar"] span');
      if (bar) {
        var pct = c.ttl > 0 ? Math.max(0, Math.min(100, 100 - (c.age_seconds / c.ttl) * 100)) : 0;
        bar.style.width = pct.toFixed(1) + '%';
      }
    }
  }

  function paintEndpoints(list) {
    for (var i = 0; i < list.length; i++) {
      var e = list[i];
      var row = document.querySelector('[data-ep="' + e.name + '"]');
      if (!row) { continue; }
      var req = row.querySelector('[data-col="req"]');
      if (req) { req.textContent = nf(e.requests); }
      var err = row.querySelector('[data-col="err"]');
      if (err) { err.textContent = nf(e.errors); }
      var avg = row.querySelector('[data-col="avg"]');
      if (avg) { avg.textContent = e.avg_ms + ' ms'; }
    }
  }

  function paintUpstream(map) {
    for (var name in map) {
      if (!Object.prototype.hasOwnProperty.call(map, name)) { continue; }
      var row = document.querySelector('[data-up="' + name + '"]');
      if (!row) { continue; }
      var s = map[name];
      var ok = row.querySelector('[data-col="ok"]');
      if (ok) { ok.textContent = nf(s.ok); }
      var fail = row.querySelector('[data-col="fail"]');
      if (fail) { fail.textContent = nf(s.fail); }
      var ms = row.querySelector('[data-col="ms"]');
      if (ms) { ms.textContent = (s.last_ms || 0) + ' ms'; }
      var gt = row.querySelector('[data-col="gettime"]');
      if (gt) {
        var gat = Number(s.last_get_at || s.last_ok_at || 0);
        gt.textContent = gat > 0
          ? new Date(gat * 1000).toISOString().replace('T', ' ').slice(0, 19) + ' UTC'
          : '—';
      }
      var et = row.querySelector('[data-col="errtime"]');
      if (et) {
        var at = Number(s.last_error_at || s.last_fail_at || 0);
        et.textContent = at > 0
          ? new Date(at * 1000).toISOString().replace('T', ' ').slice(0, 19) + ' UTC'
          : '—';
      }
      var err = row.querySelector('[data-col="err"]');
      if (err) { err.textContent = s.last_error || ''; }
    }
  }

  function paintSpaceTrack(s) {
    if (!s) { return; }
    var row = document.querySelector('[data-cache="spacetrack"]');
    if (!row) { return; }
    row.className = 'row row--' + (s.fresh ? 'fresh' : 'stale');
    var state = row.querySelector('[data-col="state"]');
    if (state) {
      state.innerHTML = '<span class="st st--' + s.class + '">' + s.state + '</span>';
    }
    var size = row.querySelector('[data-col="size"]');
    if (size) { size.textContent = s.fresh && s.size ? bytes(s.size) : '—'; }
    var age = row.querySelector('[data-col="age"]');
    if (age) { age.textContent = s.fresh ? dur(s.age_seconds) : '—'; }
    var ttl = row.querySelector('[data-col="ttl"]');
    if (ttl) { ttl.textContent = s.fresh && s.ttl > 0 ? s.ttl + 's' : '—'; }
    var vendor = row.querySelector('[data-col="vendor"]');
    if (vendor) { vendor.textContent = s.vendor || 'No replace'; }
  }

  function paintMetrics(m) {
    paintVerdict(m.overall);
    set('uptime', dur(m.uptime_seconds));
    set('redis', m.redis);
    set('requests', nf(m.requests.requests));
    set('errors', nf(m.requests.errors));
    set('avg_ms', m.requests.avg_ms);
    set('bytes', bytes(m.requests.bytes));
    set('checked', new Date(m.t * 1000).toISOString().replace('T', ' ').slice(0, 19) + ' UTC');
    paintCaches(m.caches || []);
    paintSpaceTrack(m.spacetrack);
    paintEndpoints(m.endpoints || []);
    paintUpstream(m.upstream || {});
    pushPulse(m.requests.requests);
    beat();
  }

  function paintSnapshot(s) {
    paintVerdict(s.overall);
    set('redis', s.checks && s.checks.redis ? s.checks.redis : '');
    set('uptime', dur(s.uptime_seconds));
    set('checked', s.timestamp || '');
    if (s.checks && s.checks.maintenance) {
      for (var id in s.checks.maintenance) {
        if (!Object.prototype.hasOwnProperty.call(s.checks.maintenance, id)) { continue; }
        var row = document.querySelector('[data-maint="' + id + '"]');
        if (!row) { continue; }
        var st = s.checks.maintenance[id];
        var cell = row.querySelector('[data-col="state"]');
        if (cell) {
          cell.innerHTML = '<span class="st st--' + (st.enabled ? 'stale' : 'fresh') + '">' +
            (st.enabled ? 'PAUSED' : 'LIVE') + '</span>';
        }
        var msg = row.querySelector('[data-col="msg"]');
        if (msg) { msg.textContent = st.enabled ? (st.message || '') : '—'; }
      }
    }
  }

  function handle(raw) {
    var message;
    try { message = JSON.parse(raw); } catch (e) { return; }
    // Order matters: a snapshot also carries "overall", so it has to be recognised
    // by type before the metrics shape is assumed.
    if (message.type === 'snapshot') { paintSnapshot(message); }
    else if (message.type === 'metrics') { paintMetrics(message); }
    else if (message.type === 'hello') { mode('live', 'live · 1s'); }
  }

  function startPolling() {
    if (pollTimer) { return; }
    mode('poll', 'polling · 5s');
    pollTimer = setInterval(function () {
      fetch('/v1/health', { headers: { Accept: 'application/json' }, cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (data) { paintSnapshot(data); beat(); })
        .catch(function () { mode('off', 'offline'); });
    }, 5000);
  }

  function connect() {
    if (!wsUrl || !('WebSocket' in window)) { startPolling(); return; }
    try { socket = new WebSocket(wsUrl); } catch (e) { startPolling(); return; }

    socket.onopen = function () { failures = 0; mode('live', 'live · 1s'); if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } };
    socket.onmessage = function (event) { handle(String(event.data)); };
    socket.onerror = function () { /* close follows */ };
    socket.onclose = function () {
      mode('off', 'reconnecting…');
      failures++;
      if (failures >= 3) { startPolling(); }
      var wait = Math.min(15000, 800 * failures);
      window.setTimeout(connect, wait);
    };
  }

  // The rendered page is already the first frame; the socket only makes it move.
  pushPulse(%SEED_TOTAL%);
  connect();
})();
</script>
</body>
</html>
HTML;

        return strtr($template, array(
            '%TITLE%'         => $service . ' v' . $version . ' · status',
            '%CSS%'           => rtrim($css),
            '%SERVICE%'       => $service,
            '%WS%'            => $wsAttr,
            '%CLARITY_CLASS%' => $clarity === 'ok' ? '' : ('verdict--' . $clarity),
            '%VERDICT%'       => $verdict,
            '%UPTIME%'        => $uptime,
            '%VERSION%'       => $version,
            '%REDIS%'         => $redis,
            '%CHECKED%'       => $checked,
            '%REQUESTS%'      => $requests,
            '%ERRORS%'        => $errors,
            '%AVGMS%'         => $avgMs,
            '%BYTES%'         => $bytes,
            '%CACHE_ROWS%'    => $cacheRows,
            '%ENDPOINT_ROWS%' => $endpointRows,
            '%UPSTREAM_ROWS%' => $upstreamRows,
            '%MAINT_ROWS%'    => $maintenanceRows,
            '%SEED_TOTAL%'    => (string) max(0, (int) $totals['requests']),
            '%NODES_SECTION%' => $nodesSection,
            '%NODE_BOOT%'     => json_encode(array(
                'nodes'          => CdnStats::bootNodes(),
                'nodeTipEnabled' => false,
                'strings'        => array(),
            ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            '%NODES_JS_Q%'    => \SatApi\HomePage::assetQueryFor('nodes.js'),
        ));
    }

    private static function duration($seconds)
    {
        $seconds = max(0, (int) $seconds);
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return floor($seconds / 60) . 'm';
        }
        if ($seconds < 86400) {
            return floor($seconds / 3600) . 'h ' . floor(($seconds % 3600) / 60) . 'm';
        }

        return floor($seconds / 86400) . 'd ' . floor(($seconds % 86400) / 3600) . 'h';
    }

    private static function bytes($bytes)
    {
        $bytes = (int) $bytes;
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / 1048576, 2) . ' MB';
    }
}
