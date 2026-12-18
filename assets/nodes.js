/* ==========================================================================
   Node latency tip.

   On every page that renders the shell, measure the time to the first byte of
   GET /v1/soi/omm on every CDN endpoint (EdgeOne, AnyCDN, Tencent) and on the
   current host. If another node is faster, offer to switch in a dismissible
   card in the top-right corner; if the current one is already fastest, say so
   and close the card after 7 seconds.

   Why GET with a unique query: the endpoint is what the visitor's browser
   actually talks to, and the cache-buster forces a real round trip instead of
   reading a CDN hit. We measure the response headers (the fetch resolves there)
   and cancel the body, so the probe does not download 850 KB per node.
   ========================================================================== */
(function (window, document) {
  'use strict';

  var boot = window.__SATAPI_BOOT__ || {};
  var nodes = Array.isArray(boot.nodes) ? boot.nodes.slice() : [];
  if (nodes.length === 0 || typeof window.fetch !== 'function') { return; }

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
  if (sessionGet('satapi-node-tip-cancelled') === '1') { return; }

  var hostname = String(window.location.hostname || '').toLowerCase();
  var candidates = nodes.filter(function (n) {
    return n && n.host && n.url && n.cdn && n.cdn !== 'none';
  });
  if (candidates.length === 0) { return; }

  var probeNodes = candidates.slice();
  var current = null;
  for (var i = 0; i < probeNodes.length; i++) {
    if (String(probeNodes[i].host).toLowerCase() === hostname) {
      current = probeNodes[i];
      break;
    }
  }
  if (!current) {
    current = {
      id: 'current',
      host: hostname,
      url: window.location.protocol + '//' + window.location.host,
      cdn: 'current'
    };
    probeNodes.push(current);
  }
  var currentIndex = probeNodes.indexOf(current);

  function readyToShow() {
    if (document.querySelector('[data-boot]')) { return false; }
    if (document.querySelector('[data-anm]:not([hidden])')) { return false; }
    if (document.body && document.body.classList.contains('has-announce')) { return false; }
    var consent = document.querySelector('.consent');
    if (consent && !consent.hasAttribute('hidden')) { return false; }
    return true;
  }

  function startWhenReady() {
    var tries = 0;
    if (readyToShow()) { run(); return; }
    var timer = window.setInterval(function () {
      tries++;
      if (readyToShow()) {
        window.clearInterval(timer);
        run();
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
      var url = String(node.url).replace(/\/$/, '') + '/v1/soi/omm?latency=' +
        Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
      var options = { method: 'GET', mode: 'cors', credentials: 'omit', cache: 'no-store' };
      if (controller) { options.signal = controller.signal; }

      window.fetch(url, options).then(function (response) {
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

  var tip = null;
  var closeTimer = null;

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

  function hideTip() {
    if (closeTimer !== null) { window.clearTimeout(closeTimer); closeTimer = null; }
    if (tip) { tip.hidden = true; }
  }

  function showTip(title, body, target, autoClose) {
    var el = ensureTip();
    if (closeTimer !== null) { window.clearTimeout(closeTimer); closeTimer = null; }
    el.className = 'node-tip' + (target ? '' : ' node-tip--best');
    el.querySelector('[data-node-title]').textContent = title;
    el.querySelector('[data-node-body]').textContent = body;

    var switchButton = el.querySelector('[data-node-switch]');
    var cancelButton = el.querySelector('[data-node-cancel]');
    if (target) {
      switchButton.hidden = false;
      switchButton.textContent = text('node.switch', '切换节点');
      switchButton.onclick = function () {
        hideTip();
        window.location.href = String(target.url).replace(/\/$/, '') +
          window.location.pathname + window.location.search + window.location.hash;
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

    if (autoClose) {
      closeTimer = window.setTimeout(hideTip, 7000);
    }
  }

  function run() {
    Promise.all(probeNodes.map(probe)).then(function (results) {
      var currentResult = results[currentIndex] || { ok: false, ms: Infinity };
      var bestIndex = -1;
      var bestMs = Infinity;
      for (var i = 0; i < candidates.length; i++) {
        var idx = probeNodes.indexOf(candidates[i]);
        if (idx === -1) { continue; }
        var r = results[idx];
        if (r && r.ok && r.ms < bestMs) {
          bestMs = r.ms;
          bestIndex = idx;
        }
      }
      if (bestIndex === -1) { return; }
      var bestNode = probeNodes[bestIndex];

      if (currentResult.ok && (bestIndex === currentIndex || bestMs >= currentResult.ms)) {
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
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startWhenReady);
  } else {
    startWhenReady();
  }
})(window, document);
