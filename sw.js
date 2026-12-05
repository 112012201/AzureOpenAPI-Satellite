/*
 * 启动屏的缓存层。
 *
 * 目的只有一个：复访时让 HTML 与样式表在首帧就可用，遮罩不会在内容之后才出现。
 * 策略是 stale-while-revalidate —— 先给缓存，同时后台取新版本写回去；没有缓存
 * 时退回网络。只接管同源的文档请求与 assets 下的 css/js/字体，其余一律不管。
 */
const CACHE = 'satapi-shell-v2';
const SHELL = ['/', '/assets/tokens.css', '/assets/app.css', '/assets/md3.css', '/assets/metro.css'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(SHELL)).catch(() => {}).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  const isDocument = request.mode === 'navigate';
  const isStyle = /\/assets\/[^/]+\.css$/.test(url.pathname);
  const isScript = /\/assets\/[^/]+\.js$/.test(url.pathname);
  const isAsset = /\/assets\/[^/]+\.woff2?$/.test(url.pathname);
  if (!isDocument && !isStyle && !isScript && !isAsset) return;

  // 脚本走网络优先：代码改了要立刻生效，缓存只做断网兜底。
  if (isScript) {
    event.respondWith((async () => {
      const cache = await caches.open(CACHE);
      try {
        const response = await fetch(request);
        if (response.ok) cache.put(request, response.clone());
        return response;
      } catch (e) {
        return (await cache.match(request)) || Response.error();
      }
    })());
    return;
  }

  event.respondWith((async () => {
    const cache = await caches.open(CACHE);
        // 资源必须**带查询串**匹配：本站用 `?v=<hash>` 做缓存穿透，ignoreSearch 会把
    // 旧版本当成命中，改完 CSS 手机上看到的还是旧的（实测踩过）。
    const hit = await cache.match(request, isDocument ? { ignoreSearch: true } : undefined);
    const network = fetch(request).then((response) => {
      if (response.ok) cache.put(request, response.clone());
      return response;
    }).catch(() => hit);
    return hit || network;
  })());
});
