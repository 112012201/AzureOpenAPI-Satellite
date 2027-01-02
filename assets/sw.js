/* =============================================================================
   HAM Service Network (Satellite) -- the one ServiceWorker.
   =============================================================================

   TWO JOBS, ONE SCRIPT
   --------------------
   This file used to be only the pre-answer. The shell cache lived in a second,
   static /sw.js, and both registered at scope "/" -- so the later registration
   replaced the earlier one and only one of the two jobs actually ran. Which one
   survived depended on script order, which is the worst kind of bug: silent, and
   different on a cold load than on a reload. The two are merged here, one script,
   one registration (assets/app.js -> /v1/sw).

     navigation to an API path   -> the loading screen (never cached)
     navigation to a page        -> shell cache, stale-while-revalidate
     navigation with ?season=    -> network only (a preview, not the page)
     /assets/*.css|js|woff2      -> shell cache (scripts network-first)
     everything else             -> no handler, straight to the network

   THE PRE-ANSWER
   --------------

   WHAT THIS IS
   ------------
   A "pre-answer" for headed browsers: when someone opens an API path directly in
   the address bar (https://…/v1/tle), there is nothing on screen until the upstream
   data has been resolved, which can be seconds on a cold cache. This worker answers
   that navigation IMMEDIATELY with a loading screen, hands the real request to the
   network, and swaps in the data when it arrives.

   WHAT IT DELIBERATELY DOES NOT DO
   --------------------------------
   It never touches a request whose `mode` is not "navigate". That single check is
   the whole safety story:

     - curl, wget, CI jobs, monitors, CDN probes, and every fetch()/XHR from a page
       bypass this worker entirely -- their bytes, headers and timing are unchanged;
     - the landing page's own API calls are unaffected;
     - a ServiceWorker can therefore never make the API slower or alter a response
       for a machine client.

   It also never caches an API response. This is a presentation layer, not a cache:
   every load fetches live, so it cannot serve stale data or hide a 5xx.

   WHY THE LOADING PAGE FETCHES THE DATA ITSELF
   --------------------------------------------
   `respondWith` commits the response at the moment it returns, and a navigation
   response cannot be replaced afterwards. So the worker returns a tiny document and
   that document performs the fetch -- a plain `fetch()` (mode "same-origin"), which
   the worker passes straight through because it is not a navigation. No loop, no
   streaming hacks.

   The same document is the only place a browser can read the CDN's cache headers
   for the call it just made, which is why the cache mode is reported there: on a
   same-origin fetch nothing is hidden by CORS, so `EO-Cache-Status` (EdgeOne) and
   `X-Cache-Status` (SCDN) are both visible. SCDN reuses the header name this
   application already emits, so the ORIGIN verdict is read from
   `X-Origin-Cache-Status` -- see lib/Api/Endpoints/Base.php for the measurement.

   AN HTML RESPONSE IS A PAGE, NOT DATA
   ------------------------------------
   Several API paths answer a browser with a real HTML document rather than data:
   /v1/health renders the status dashboard, /v1/status always does, and a site in
   maintenance answers with the maintenance page. Dumping those into the payload
   <pre> showed a visitor the page's SOURCE -- every tag and stylesheet href as text
   -- and then called it "the data".

   So the loading screen now decides from the RESPONSE, not from a path list that
   would drift the moment a new HTML-capable route is added: if the fetched
   Content-Type is HTML, the document is replaced with it (document.open/write), and
   the visitor gets the page exactly as the server designed it -- same styles, same
   scripts, same URL. Anything else keeps the pre-answer panel, which is what that
   panel is for.

   The Accept header asks for HTML first for the same reason: a route that can answer
   either representation must be asked as a browser would ask, or the worker would
   keep receiving JSON from a path whose whole point is the dashboard.
   ========================================================================== */

'use strict';

/* Bump when either job changes. The browser re-fetches this file on navigation,
   but an installed worker keeps running until the new one activates; skipWaiting()
   below makes that immediate. */
const VERSION = 'satapi-sw-8';

/* The shell cache: the pages and stylesheets a repeat visit can paint from before
   the network answers. Named with its own version because an old cache with a
   different strategy must never be silently reused; activate() deletes the rest. */
const SHELL_CACHE = 'satapi-shell-v5';
const SHELL = ['/', '/assets/tokens.css', '/assets/app.css', '/assets/md3.css', '/assets/metro.css'];

/* Paths whose navigation is pre-answered. Explicit, not a heuristic: a worker that
   guesses can swallow a page it has no business rendering. */
function isApiPath(pathname) {
  /* The worker's own script must never be pre-answered: opening /v1/sw in a tab
     should show the JavaScript, not a loading screen that tries to JSON-parse it.
     (`/v1/sw` sits under /v1/, so the prefix test below would otherwise catch it.) */
  if (pathname === '/v1/sw') { return false; }
  if (pathname === '/v1' || pathname.indexOf('/v1/') === 0) { return true; }
  if (pathname === '/tle' || pathname.indexOf('/tle/') === 0) { return true; }
  if (pathname.indexOf('/satnogs/') === 0) { return true; }
  if (pathname.indexOf('/amsat/') === 0) { return true; }
  if (pathname === '/health' || pathname === '/status') { return true; }
  // Historical .php shims: /tle_weather.php, /health.php, ...
  if (/^\/[A-Za-z0-9_]+\.php$/.test(pathname)) { return true; }
  return false;
}

const TEXT = {
  'zh-Hans': {
    loading: '数据正在载入，请等待数据传输完成…',
    hint: '正在向源站请求最新数据',
    error: '数据加载失败',
    retry: '重试',
    back: '返回总览',
    edge: '边缘缓存',
    origin: '源站缓存',
    endpoint: '地址',
    elapsed: '耗时',
    status: '状态码',
    unknown: '未提供'
  },
  'zh-Hant': {
    loading: '資料正在載入，請等待資料傳輸完成…',
    hint: '正在向源站請求最新資料',
    error: '資料載入失敗',
    retry: '重試',
    back: '返回總覽',
    edge: '邊緣快取',
    origin: '源站快取',
    endpoint: '位址',
    elapsed: '耗時',
    status: '狀態碼',
    unknown: '未提供'
  },
  'en': {
    loading: 'Loading data, please wait for the transfer to complete…',
    hint: 'Requesting the latest data from the origin',
    error: 'The data could not be loaded',
    retry: 'Retry',
    back: 'Back to overview',
    edge: 'Edge cache',
    origin: 'Origin cache',
    endpoint: 'Address',
    elapsed: 'Elapsed',
    status: 'Status',
    unknown: 'not reported'
  }
};

function loaderPage(origin, pathAndQuery) {
  const lang = (navigator.language || 'en').toLowerCase();
  const code = lang.indexOf('zh-hant') === 0 || lang.indexOf('zh-tw') === 0 || lang.indexOf('zh-hk') === 0
    ? 'zh-Hant'
    : (lang.indexOf('zh') === 0 ? 'zh-Hans' : 'en');
  const t = TEXT[code];

  /* The payload is embedded as JSON, not as HTML, so the page can render it as text
     without any risk of the API's own output being interpreted as markup. */
  /* `path` is carried separately from `url` so the tab title can read "HTTP 200 ·
     /v1/tle" instead of the full origin. */
  const boot = JSON.stringify({ t: t, url: origin + pathAndQuery, path: pathAndQuery, code: code });

  return `<!DOCTYPE html>
<html lang="${code}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<link rel="icon" type="image/svg+xml" href="/assets/brand/satapi-mark.svg">
<link rel="alternate icon" href="/favicon.ico" sizes="16x16 32x32 48x48" type="image/x-icon">
<link rel="alternate icon" href="/favicon-32x32.png" sizes="32x32" type="image/png">
<link rel="alternate icon" href="/favicon-16x16.png" sizes="16x16" type="image/png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<title>${t.loading}</title>
<style>
  :root { color-scheme: light; --mono: ui-monospace, SFMono-Regular, "Cascadia Mono", Consolas, monospace; }
  * { box-sizing: border-box; }
  html, body { margin: 0; background: #f2f5f7; color: #101619; }
  body {
    font: 15px/1.7 -apple-system, "Segoe UI", Roboto, "Noto Sans SC", "Noto Sans TC", system-ui, sans-serif;
    -webkit-font-smoothing: antialiased; padding: 0 20px;
  }
  .wrap { max-width: 780px; margin: 0 auto; padding: 34px 0 64px; }
  .top { display: flex; align-items: center; gap: 12px; padding-bottom: 14px; border-bottom: 1px solid #dbe3e8; }
  .mark { width: 30px; height: 30px; flex: none; }
  .brand { font-weight: 600; letter-spacing: -.01em; }
  .brand small { display: block; font-weight: 400; color: #59656e; font-size: 12px; letter-spacing: .02em; }
  .path {
    margin-left: auto; font-family: var(--mono); font-size: 12.5px; color: #59656e;
    text-align: right; overflow-wrap: anywhere; max-width: 55%;
  }
  .head { margin: 26px 0 0; }
  .title { margin: 0; font-size: 20px; font-weight: 600; letter-spacing: -.01em; }
  .hint { margin: 3px 0 0; color: #59656e; font-size: 13.5px; }
  .track { margin: 16px 0 0; height: 2px; background: #dbe3e8; overflow: hidden; }
  .track > i { display: block; height: 100%; width: 32%; background: #006e7d; animation: sweep 1.15s ease-in-out infinite; }
  @keyframes sweep { from { transform: translateX(-100%); } to { transform: translateX(340%); } }
  @media (prefers-reduced-motion: reduce) { .track > i { animation: none; width: 100%; opacity: .45; } }
  .meta { margin: 22px 0 0; border-top: 1px solid #dbe3e8; }
  .meta > div { padding: 9px 0; border-bottom: 1px solid #dbe3e8; font-size: 13px; overflow-wrap: anywhere; }
  .meta > div:first-child { font-family: var(--mono); font-size: 12.5px; }
  pre {
    margin: 20px 0 0; padding: 14px 16px; max-height: 58vh; overflow: auto;
    background: #eef2f4; border-left: 2px solid #006e7d;
    font-family: var(--mono); font-size: 12.5px; line-height: 1.55;
    white-space: pre-wrap; word-break: break-word;
  }
  .actions { margin-top: 22px; display: flex; gap: 10px; flex-wrap: wrap; }
  button, a.btn {
    font: inherit; font-size: 13.5px; padding: 9px 16px; border: 1px solid #dbe3e8;
    background: #fff; color: #101619; cursor: pointer; text-decoration: none;
  }
  button:hover, a.btn:hover { border-color: #006e7d; color: #006e7d; }
  .err { color: #8c2f2f; }
  [hidden] { display: none !important; }
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <svg class="mark" viewBox="0 0 64 64" aria-hidden="true" focusable="false">
      <path d="M20 3H61V44L44 61H3V20Z" fill="#006E7D"></path>
      <path d="M12 50C22 34 34 24 50 16" fill="none" stroke="#F3F6F8" stroke-width="7" stroke-linecap="round"></path>
      <circle cx="50" cy="16" r="6.8" fill="#7C3AED"></circle>
    </svg>
    <div class="brand">HAM Service Network (Satellite)<small>Satellite orbit and metadata API</small></div>
    <code class="path" id="path"></code>
  </div>

  <div class="head">
    <p class="title" id="title">${t.loading}</p>
    <p class="hint" id="hint">${t.hint}</p>
  </div>
  <div class="track" id="bar"><i></i></div>

  <div class="meta" id="meta" hidden>
    <div id="m-endpoint"></div>
    <div id="m-edge"></div>
    <div id="m-origin"></div>
    <div id="m-status"></div>
  </div>

  <pre id="payload" hidden></pre>

  <div class="actions" id="actions" hidden>
    <button type="button" id="retry">${t.retry}</button>
    <a class="btn" href="/">${t.back}</a>
  </div>
</div>

<script>
(function () {
  var boot = ${boot};
  var t = boot.t;
  var pathEl = document.getElementById('path');
  if (pathEl) { pathEl.textContent = boot.path; }
  var el = function (id) { return document.getElementById(id); };
  /* 每次尝试的起点，在 load() 里重置。
     原来这里只取一次页面加载时间，report() 又一直拿它做减法——于是"重试"报出的
     是"页面打开了多久"，不是"这次请求用了多久"。实测 40 分钟后点重试显示
     2431579ms，而真实请求只有几百毫秒。 */
  var started = 0;
  var attempts = 0;

  /* An HTML answer replaces this document outright.
     document.open() resets the parser, so the written markup becomes the page: its
     own styles and scripts run, and relative URLs resolve against the same address
     the visitor typed (the document URL does not change). The URL bar keeps showing
     the API path, which is correct -- that is the resource they asked for. Wrapped
     in try/catch because a browser that refuses a programmatic document write must
     still show the payload rather than an empty screen. */
  function adoptDocument(html) {
    try {
      document.open();
      document.write(html);
      document.close();
      return true;
    } catch (e) {
      return false;
    }
  }

  function report(response, text, error) {
    el('bar').hidden = true;

    if (error) {
      el('title').textContent = t.error;
      el('title').className = 'title err';
      el('hint').textContent = String(error);
      el('actions').hidden = false;
      /* The tab keeps the title it was created with until someone changes it. It
         said "loading…" and would have kept saying it after the request failed, so
         the tab is updated in every branch, not just the happy one. */
      document.title = t.error + ' · ' + boot.path;
      return;
    }

    el('title').textContent = 'HTTP ' + response.status;
    el('hint').textContent = '';
    el('actions').hidden = false;

    /* Same reason as above: with three of these open the browser showed three tabs
       all titled "loading…", which is indistinguishable from three stuck requests. */
    document.title = 'HTTP ' + response.status + ' · ' + boot.path;

    /* Headers are only readable because this is a same-origin fetch. SCDN overwrites
       X-Cache-Status with its own verdict, so the origin's answer is read from
       X-Origin-Cache-Status; when that header is absent (an older cached response)
       the raw X-Cache-Status is still shown, labelled as what it is. */
    var edge = response.headers.get('eo-cache-status') || response.headers.get('x-cache-status') || t.unknown;
    var origin = response.headers.get('x-origin-cache-status') || t.unknown;
    var originAge = response.headers.get('x-origin-cache-age');

    /* The media type is shown because it is the answer to "did I get TLE text or
       JSON?" -- a question the URL alone no longer answers now that ?json=true
       changes the result without changing the path. */
    var type = response.headers.get('content-type') || '';
    var media = type.split(';')[0].trim() || t.unknown;

    /* The page the server wrote, not a text rendering of its source. Checked before
       any of the panel's own labels are touched: after a successful swap none of them
       exist any more. */
    if (type.indexOf('html') !== -1 && text.replace(/\s+/g, '') !== '') {
      if (adoptDocument(text)) { return; }
    }

    el('m-endpoint').textContent = t.endpoint + ': ' + boot.url;
    el('m-edge').textContent = t.edge + ': ' + edge;
    el('m-origin').textContent = t.origin + ': ' + origin + (originAge ? ' (age ' + originAge + 's)' : '');
    el('m-status').textContent = t.status + ': ' + response.status + ' · ' + media
      + ' · ' + t.elapsed + ': ' + (Date.now() - started) + 'ms';
    el('meta').hidden = false;

    var body = text;
    if (type.indexOf('json') !== -1) {
      try { body = JSON.stringify(JSON.parse(text), null, 2); } catch (e) { /* keep raw */ }
    }
    el('payload').textContent = body;
    el('payload').hidden = false;
  }

  function load() {
    attempts++;
    started = Date.now();
    el('bar').hidden = false;
    el('title').textContent = t.loading;
    el('title').className = 'title';
    el('hint').textContent = t.hint;
    el('meta').hidden = true;
    el('payload').hidden = true;
    el('actions').hidden = true;
    document.title = t.loading;

    /* Not a navigation, so the ServiceWorker passes it straight through to the
       network. cache: 'no-store' makes sure a browser cache cannot answer with an
       older copy and make the reported edge status a lie.

       TEXT IS ASKED FOR FIRST, and that is the point of this header. It used to ask
       for application/json first, which made every TLE path render JSON in the
       browser even though the default representation is standard TLE text -- the
       Accept header was silently outvoting the default. JSON is now requested by the
       caller, with ?json=true, and an explicit query parameter outranks Accept (see
       Request::format()), so the switch still works with this header in place. */
    /* Follow the same route the page chose (assets/nodes.js stores it): a direct
       fetch to the fastest node, no redirect. Only the page's own origin has a
       stored route, so a node host and a fresh profile stay same-origin. */
    var target = boot.url;
    var cors = false;
    try {
      var saved = JSON.parse(window.localStorage.getItem('satapi-route') || 'null');
      if (saved && saved.url && saved.at && (Date.now() - saved.at) < 600000) {
        target = String(saved.url).replace(/\\/$/, '') + boot.path;
        cors = true;
      }
    } catch (e) { /* no stored route */ }
    fetch(target, {
      cache: 'no-store',
      mode: cors ? 'cors' : 'same-origin',
      credentials: cors ? 'omit' : 'same-origin',
      /* HTML first: /v1/health and /v1/status answer a browser with a dashboard, and
         asking for text/plain would be the worker choosing the wrong representation
         for a path whose whole purpose is that page. text/plain;q=0.9 keeps TLE paths
         returning TLE text -- the server's format() never answers HTML for them (the
         TLE routes ignore Accept entirely: their format is ?json=). */
      headers: { 'accept': 'text/html, application/xhtml+xml, text/plain;q=0.9, */*;q=0.8' }
    }).then(function (response) {
      return response.text().then(function (text) { report(response, text, null); });
    }).catch(function (err) {
      report(null, '', err && err.message ? err.message : 'network error');
    });
  }

  el('retry').addEventListener('click', load);
  load();
})();
</script>
</body>
</html>`;
}

self.addEventListener('install', function (event) {
  // Take over immediately: a worker waiting for every tab to close would never
  // activate on a site people keep open. Called first, not after the preload --
  // a slow or failing preload must not hold the new worker in `waiting`.
  self.skipWaiting();
  // Preload what a first paint needs. A failed preload (a maintenance window
  // answering 503 for '/') must not block install: the cache is an optimisation.
  event.waitUntil(
    caches.open(SHELL_CACHE)
      .then(function (cache) { return cache.addAll(SHELL); })
      .catch(function () {})
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys()
      .then(function (keys) {
        return Promise.all(keys.filter(function (key) { return key !== SHELL_CACHE; })
          .map(function (key) { return caches.delete(key); }));
      })
      .then(function () { return self.clients.claim(); })
  );
});

/* Stale-while-revalidate for a page or a stylesheet: the cached copy paints now,
   the network copy lands in the cache for next time.

   A document carrying `?season=` is NOT that case. It is a one-off preview of a
   different document, while `/` is the normal one; matching them with ignoreSearch
   made whichever was cached first answer for both, so switching to Christmas and
   then dropping the parameter could keep the Christmas page (and, with a cached
   `/`, the preview itself could show the plain page). A themed document is
   therefore network-only: never read from this cache, never written to it. */
function shellResponse(request, isDocument) {
  var themed = false;
  if (isDocument) {
    try { themed = new URL(request.url).searchParams.has('season'); } catch (e) { themed = false; }
  }
  if (themed) {
    return fetch(request);
  }

  return caches.open(SHELL_CACHE).then(function (cache) {
    return cache.match(request, isDocument ? { ignoreSearch: true } : undefined).then(function (hit) {
      var network = fetch(request).then(function (response) {
        if (response.ok) { cache.put(request, response.clone()); }
        return response;
      }).catch(function () { return hit; });

      return hit || network;
    });
  });
}

/* Scripts are network-first: a changed file must take effect on the next load, and
   the cache is only the offline fallback. */
function scriptResponse(request) {
  return caches.open(SHELL_CACHE).then(function (cache) {
    return fetch(request).then(function (response) {
      if (response.ok) { cache.put(request, response.clone()); }
      return response;
    }).catch(function () {
      return cache.match(request).then(function (hit) { return hit || Response.error(); });
    });
  });
}

/* An API navigation must keep the real HTTP status when the route is in
   maintenance. The pre-answer used to answer 200 unconditionally, so a 503
   maintenance page only carried a 503 status for visitors without this worker.
   Ask the network for headers first; return any non-2xx response as the
   navigation itself, and keep the loading page only for a successful route. */
function apiNavigation(request, url) {
  const target = url.pathname + url.search;
  const probe = fetch(target, {
    cache: 'no-store',
    credentials: 'same-origin',
    redirect: 'follow',
    headers: { 'accept': 'text/html, application/xhtml+xml, text/plain;q=0.9, */*;q=0.8' }
  }).then(function (response) {
    if (!response.ok) { return response; }
    try {
      if (response.body && typeof response.body.cancel === 'function') {
        const cancelled = response.body.cancel();
        if (cancelled && typeof cancelled.catch === 'function') { cancelled.catch(function () {}); }
      }
    } catch (e) { /* body already consumed */ }
    return null;
  }).catch(function () { return null; });

  return probe.then(function (answer) {
    if (answer) { return answer; }
    return new Response(loaderPage(url.origin, target), {
      status: 200,
      headers: {
        'Content-Type': 'text/html; charset=utf-8',
        // Never let a CDN or the browser cache the loading screen: it must not
        // outlive the worker that produced it.
        'Cache-Control': 'no-store',
        'X-Satapi-Preanswer': VERSION
      }
    });
  });
}

self.addEventListener('fetch', function (event) {
  const request = event.request;

  // Non-GET and cross-origin requests are none of this worker's business.
  if (request.method !== 'GET') { return; }

  let url;
  try { url = new URL(request.url); } catch (e) { return; }

  if (url.origin !== self.location.origin) { return; }

  if (request.mode === 'navigate') {
    // An API path gets the loading screen; a page gets the shell cache.
    if (isApiPath(url.pathname)) {
      event.respondWith(apiNavigation(request, url));
      return;
    }

    event.respondWith(shellResponse(request, true));
    return;
  }

  if (/^\/assets\/[^/]+\.js$/.test(url.pathname)) {
    event.respondWith(scriptResponse(request));
    return;
  }

  if (/^\/assets\/[^/]+\.(?:css|woff2?)$/.test(url.pathname)) {
    event.respondWith(shellResponse(request, false));
  }
});
