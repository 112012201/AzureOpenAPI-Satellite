/* ==========================================================================
   Node latency probe, switch tip, per-node latency display, and automatic API
   routing.

   On every page that renders the shell (and on the status board) this measures
   the time to the first byte of GET /v1/health on every configured node, fills
   [data-node-latency] cells, and — when the tip is enabled — offers the fastest
   CDN node (or says the current one is already fastest) in the top-right card.
   Its 400ms motion is symmetric: the primary-colour card fades in, the colour
   sweeps right to left to reveal the content, and exit replays that in reverse
   (colour sweeps across, then the whole card fades out).

   Every node now resolves directly to its own CDN or the origin (2027-01-02);
   there is no 302 between a node host and its target. On entry hosts that are
   not themselves a node (the primary sat.hamservice.net and the authskin
   hostnames) the best measured node is also used as the API route: same-origin
   read-only GET/HEAD calls under /v1, /tle, /satnogs, /amsat, /health and
   /status are sent straight to the fastest node with CORS, without any 301/302.
   The node's response carries X-Routing-for naming the host that answered.
   State-changing and cookie-dependent endpoints (consent, admin, maintenance,
   the worker script) stay on the page's own origin. The chosen base is cached
   in localStorage for a short while so the first calls of the next page load
   are routed too.

   The probe is a small unique-query GET so the cache cannot hide the round
   trip; the body is cancelled once headers arrive.
   ========================================================================== */
(function (window, document) {
  'use strict';

  var boot = window.__SATAPI_BOOT__ || {};
  var registryNodes = Array.isArray(boot.nodes) ? boot.nodes.slice() : [];
  var nodes = registryNodes.slice();
  if (nodes.length === 0 || typeof window.fetch !== 'function') { return; }
  var nativeFetch = window.fetch.bind(window);

  var strings = boot.strings || {};
  function text(key, fallback) {
    return (typeof strings[key] === 'string' && strings[key]) ? strings[key] : fallback;
  }
  function format(template, vars) {
    var out = String(template);
    for (var k in vars) {
      if (Object.prototype.hasOwnProperty.call(vars, k)) {
        out = out.split('{' + k + '}').join(String(vars[k]));
      }
    }
    return out;
  }

  function sessionGet(key) {
    try { return window.sessionStorage.getItem(key); } catch (e) { return null; }
  }
  function sessionSet(key, value) {
    try { window.sessionStorage.setItem(key, value); } catch (e) { /* private mode */ }
  }

  var reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var hostname = String(window.location.hostname || '').toLowerCase();
  var current = null;
  for (var i = 0; i < nodes.length; i++) {
    if (String(nodes[i].host).toLowerCase() === hostname) { current = nodes[i]; break; }
  }
  if (!current) {
    current = {
      id: 'current',
      host: hostname,
      url: window.location.protocol + '//' + window.location.host,
      cdn: 'current'
    };
    nodes.push(current);
  }
  var currentIndex = nodes.indexOf(current);
  var candidates = nodes.filter(function (n) {
    return n && n.host && n.url && n.cdn && n.cdn !== 'none';
  });
  var tipEnabled = boot.nodeTipEnabled !== false
    && candidates.length > 0
    && sessionGet('satapi-node-tip-cancelled') !== '1';

  /* ---------------------------------------------------------- auto routing */
  var ROUTE_KEY = 'satapi-route';
  var ROUTE_TTL = 10 * 60 * 1000;   // keep a measured route for ten minutes
  var nodeHosts = {};
  for (var nd = 0; nd < registryNodes.length; nd++) {
    nodeHosts[String(registryNodes[nd].host || '').toLowerCase()] = true;
  }
  var isNodeHost = !!nodeHosts[hostname];
  var routableRe = /^\/(?:v1|tle|satnogs|amsat|health|status)(?:\/|$)/;
  var localOnlyRe = /^\/(?:v1\/consent(?:\/|$)|v1\/admin(?:\/|$)|v1\/maintenance$|v1\/sw$)/;
  var routeBase = '';

  function loadRoute() {
    try {
      var raw = window.localStorage.getItem(ROUTE_KEY);
      if (!raw) { return ''; }
      var saved = JSON.parse(raw);
      if (!saved || !saved.url || !saved.at || (Date.now() - saved.at) > ROUTE_TTL) { return ''; }
      return String(saved.url).replace(/\/$/, '');
    } catch (e) { return ''; }
  }
  function saveRoute(base) {
    try {
      if (base) { window.localStorage.setItem(ROUTE_KEY, JSON.stringify({ url: base, at: Date.now() })); }
      else { window.localStorage.removeItem(ROUTE_KEY); }
    } catch (e) { /* private mode: routing still works for this page */ }
  }
  function setRoute(base) {
    var next = String(base || '').replace(/\/$/, '');
    if (next && next === window.location.origin) { next = ''; }
    if (next === routeBase) { return; }
    routeBase = next;
    saveRoute(next);
    try { window.dispatchEvent(new CustomEvent('satapi:route', { detail: { base: next } })); } catch (e) { /* old browsers */ }
  }
  function routableURL(value) {
    try {
      var u = new URL(String(value), window.location.href);
      if (u.origin !== window.location.origin) { return null; }
      if (!routableRe.test(u.pathname) || localOnlyRe.test(u.pathname)) { return null; }
      return u;
    } catch (e) { return null; }
  }
  function hasAuthorization(init) {
    var h = init && init.headers;
    if (!h) { return false; }
    if (typeof h.forEach === 'function') {
      var found = false;
      h.forEach(function (value, key) { if (String(key).toLowerCase() === 'authorization') { found = true; } });
      return found;
    }
    for (var key in h) {
      if (Object.prototype.hasOwnProperty.call(h, key) && String(key).toLowerCase() === 'authorization') { return true; }
    }
    return false;
  }
  if (!isNodeHost) { routeBase = loadRoute(); }

  window.fetch = function (input, init) {
    if (!isNodeHost && routeBase && typeof input === 'string') {
      var u = routableURL(input);
      var method = String((init && init.method) || 'GET').toUpperCase();
      if (u && (method === 'GET' || method === 'HEAD') && !hasAuthorization(init)) {
        var routed = {};
        if (init) {
          for (var key in init) {
            if (Object.prototype.hasOwnProperty.call(init, key)) { routed[key] = init[key]; }
          }
        }
        routed.mode = 'cors';
        routed.credentials = 'omit';
        return nativeFetch(routeBase + u.pathname + u.search, routed).catch(function (err) {
          if (err && err.name === 'AbortError') { throw err; }
          return nativeFetch(input, init);
        });
      }
    }
    return nativeFetch(input, init);
  };

  function pickRoute(results) {
    if (isNodeHost || !nativeFetch) { return; }
    var currentResult = results[currentIndex] || { ok: false, ms: Infinity };
    var best = null;
    var bestMs = Infinity;
    for (var i = 0; i < nodes.length; i++) {
      var n = nodes[i];
      var r = results[i];
      if (!n || n === current || !n.url || !r || !r.ok) { continue; }
      if (n.cdn === 'none') { continue; }
      if (String(n.host).toLowerCase() === hostname) { continue; }
      if (r.ms < bestMs) { best = n; bestMs = r.ms; }
    }
    if (!best) { setRoute(''); return; }
    var gain = currentResult.ok ? currentResult.ms - bestMs : Infinity;
    var worth = !currentResult.ok || (gain >= SWITCH_MIN_MS && gain >= currentResult.ms * SWITCH_MIN_RATIO);
    setRoute(worth ? String(best.url).replace(/\/$/, '') : '');
  }

  function readyToShow() {
    if (document.querySelector('[data-boot]')) { return false; }
    if (document.querySelector('[data-anm]:not([hidden])')) { return false; }
    if (document.body && document.body.classList.contains('has-announce')) { return false; }
    var consent = document.querySelector('.consent');
    if (consent && !consent.hasAttribute('hidden')) { return false; }
    return true;
  }

  function whenReady(callback) {
    var tries = 0;
    if (readyToShow()) { callback(); return; }
    var timer = window.setInterval(function () {
      tries++;
      if (readyToShow()) {
        window.clearInterval(timer);
        callback();
      } else if (tries >= 90) {
        window.clearInterval(timer);
      }
    }, 500);
  }

  function probe(node) {
    return new Promise(function (resolve) {
      var controller = (typeof window.AbortController === 'function') ? new window.AbortController() : null;
      var timeout = window.setTimeout(function () {
        if (controller) { controller.abort(); }
      }, 8000);
      var now = (window.performance && typeof window.performance.now === 'function')
        ? function () { return window.performance.now(); }
        : function () { return Date.now(); };
      var started = now();
      var url = String(node.url).replace(/\/$/, '') + '/v1/health?latency=' +
        Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
      var options = { method: 'GET', mode: 'cors', credentials: 'omit', cache: 'no-store' };
      if (controller) { options.signal = controller.signal; }

      nativeFetch(url, options).then(function (response) {
        var ms = Math.max(0, Math.round(now() - started));
        window.clearTimeout(timeout);
        if (!response.ok) {
          resolve({ ok: false, ms: Infinity });
          return;
        }
        try {
          if (response.body && typeof response.body.cancel === 'function') {
            var cancelled = response.body.cancel();
            if (cancelled && typeof cancelled.catch === 'function') { cancelled.catch(function () {}); }
          }
        } catch (e) { /* body already consumed or locked */ }
        resolve({ ok: true, ms: ms });
      }, function () {
        window.clearTimeout(timeout);
        resolve({ ok: false, ms: Infinity });
      });
    });
  }

  var latencyReading = {};
  function updateLatency(results) {
    latencyReading = {};
    for (var i = 0; i < nodes.length; i++) {
      var r = results[i] || { ok: false, ms: Infinity };
      latencyReading[nodes[i].id] = r.ok ? r.ms : null;
      var cells = document.querySelectorAll('[data-node-latency="' + nodes[i].id + '"]');
      for (var j = 0; j < cells.length; j++) {
        cells[j].textContent = r.ok ? (r.ms + ' ms') : '—';
      }
    }
    window.__SATAPI_NODE_LATENCY__ = latencyReading;
    try {
      window.dispatchEvent(new CustomEvent('satapi:node-latency', { detail: latencyReading }));
    } catch (e) { /* old browsers: the DOM cells were still updated */ }
  }

  var TIP_ANIMATION_MS = 400; // 100ms fade + 300ms colour sweep in app.css
  var tip = null;
  var closeTimer = null;
  var leaveTimer = null;

  function ensureTip() {
    if (tip) { return tip; }
    tip = document.createElement('aside');
    tip.className = 'node-tip';
    tip.setAttribute('role', 'status');
    tip.setAttribute('aria-live', 'polite');
    tip.setAttribute('data-node-tip', '');
    tip.hidden = true;
    tip.innerHTML = '<div class="node-tip__head"><span class="node-tip__dot" aria-hidden="true"></span>'
      + '<strong class="node-tip__title" data-node-title></strong></div>'
      + '<p class="node-tip__body" data-node-body></p>'
      + '<div class="node-tip__actions">'
      + '<button class="btn btn--sm" type="button" data-node-switch hidden></button>'
      + '<button class="btn btn--sm btn--ghost" type="button" data-node-cancel></button>'
      + '</div>';
    document.body.appendChild(tip);
    return tip;
  }

  function finishHide(after) {
    if (tip) {
      tip.hidden = true;
      tip.classList.remove('node-tip--enter', 'node-tip--leaving');
      tip.style.pointerEvents = '';
    }
    if (after) { after(); }
  }

  function hideTip(after) {
    if (closeTimer !== null) { window.clearTimeout(closeTimer); closeTimer = null; }
    if (!tip || tip.hidden) {
      if (leaveTimer !== null) { window.clearTimeout(leaveTimer); leaveTimer = null; }
      if (after) { after(); }
      return;
    }
    if (after) { tip.__afterHide = after; }
    if (reducedMotion) {
      var pending = tip.__afterHide;
      tip.__afterHide = null;
      finishHide(pending);
      return;
    }
    if (leaveTimer !== null) { window.clearTimeout(leaveTimer); }
    tip.classList.remove('node-tip--enter');
    tip.style.pointerEvents = 'none';
    tip.classList.add('node-tip--leaving');
    leaveTimer = window.setTimeout(function () {
      leaveTimer = null;
      var cb = tip ? tip.__afterHide : null;
      if (tip) { tip.__afterHide = null; }
      finishHide(cb);
    }, TIP_ANIMATION_MS);
  }

  function showTip(title, body, target, autoClose) {
    var el = ensureTip();
    if (closeTimer !== null) { window.clearTimeout(closeTimer); closeTimer = null; }
    if (leaveTimer !== null) { window.clearTimeout(leaveTimer); leaveTimer = null; }
    el.__afterHide = null;
    el.className = 'node-tip' + (target ? '' : ' node-tip--best');
    el.querySelector('[data-node-title]').textContent = title;
    el.querySelector('[data-node-body]').textContent = body;

    var switchButton = el.querySelector('[data-node-switch]');
    var cancelButton = el.querySelector('[data-node-cancel]');
    if (target) {
      switchButton.hidden = false;
      switchButton.textContent = text('node.switch', '切换节点');
      switchButton.onclick = function () {
        hideTip(function () {
          window.location.href = String(target.url).replace(/\/$/, '') +
            window.location.pathname + window.location.search + window.location.hash;
        });
      };
      cancelButton.textContent = text('node.cancel', '取消');
      cancelButton.onclick = function () {
        sessionSet('satapi-node-tip-cancelled', '1');
        hideTip();
      };
    } else {
      switchButton.hidden = true;
      switchButton.onclick = null;
      cancelButton.textContent = text('node.close', '关闭');
      cancelButton.onclick = function () { hideTip(); };
    }

    el.hidden = false;
    el.style.pointerEvents = '';
    if (!reducedMotion) {
      el.classList.remove('node-tip--enter');
      void el.offsetWidth;
      el.classList.add('node-tip--enter');
      window.setTimeout(function () {
        if (tip && tip.classList.contains('node-tip--enter') && !el.hidden) {
          el.classList.remove('node-tip--enter');
        }
      }, TIP_ANIMATION_MS);
    }

    if (autoClose) {
      closeTimer = window.setTimeout(function () {
        closeTimer = null;
        hideTip();
      }, 7000);
    }
  }

  // A 1ms difference is noise, not a reason to move a visitor off their
  // current node. Only offer the switch when the gain is both proportionally
  // and absolutely meaningful.
  var SWITCH_MIN_RATIO = 0.15;
  var SWITCH_MIN_MS = 30;

  function decideTip(results) {
    if (!tipEnabled) { return; }
    var currentResult = results[currentIndex] || { ok: false, ms: Infinity };
    var bestIndex = -1;
    var bestMs = Infinity;
    for (var i = 0; i < candidates.length; i++) {
      var idx = nodes.indexOf(candidates[i]);
      if (idx === -1) { continue; }
      var r = results[idx];
      if (r && r.ok && r.ms < bestMs) {
        bestMs = r.ms;
        bestIndex = idx;
      }
    }
    if (bestIndex === -1) { return; }
    var bestNode = nodes[bestIndex];

    var gain = currentResult.ok ? currentResult.ms - bestMs : Infinity;
    var worthSwitching = !currentResult.ok || (bestIndex !== currentIndex
      && gain >= SWITCH_MIN_MS && gain >= currentResult.ms * SWITCH_MIN_RATIO);
    if (!worthSwitching) {
      showTip(
        text('node.best.title', '当前已在最佳延迟节点'),
        format(text('node.best.body', '当前节点 {host} 延迟最低：{ms} ms。'), {
          host: current.host,
          ms: currentResult.ms
        }),
        null,
        true
      );
      return;
    }

    showTip(
      text('node.faster.title', '发现更低延迟节点'),
      format(text('node.faster.body', '当前 {current}：{current_ms} ms；{best}：{best_ms} ms'), {
        current: current.host,
        current_ms: currentResult.ok ? currentResult.ms : '—',
        best: bestNode.host,
        best_ms: bestMs
      }),
      bestNode,
      false
    );
  }

  var lastResults = null;
  function probeAndDisplay(showTip) {
    Promise.all(nodes.map(probe)).then(function (results) {
      lastResults = results;
      updateLatency(results);
      pickRoute(results);
      if (showTip) { decideTip(results); }
    });
  }

  /* Measure before the boot/consent layers finish: routing decisions should apply
     to the first API calls, not only after the overlays close. */
  probeAndDisplay(false);

  whenReady(function () {
    if (lastResults) { decideTip(lastResults); } else { probeAndDisplay(true); }
    if (document.querySelector('[data-node-latency]')) {
      window.setInterval(function () { probeAndDisplay(false); }, 30000);
    }
  });
})(window, document);
