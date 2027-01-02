/*
 * Build the animated visiting cards: one Chinese, one English.
 *
 * Each output is a single self-contained HTML file — the Saira webfont is inlined
 * as base64 and the animated mark is inlined as SVG — so the card opens offline,
 * forward to anyone, and never depends on the site being up. The same file is what
 * gets rasterised to PNG below, so the still and the animation cannot drift.
 *
 * USAGE
 *   node bin/build-card.js                # write the two cards + their PNGs
 *   node bin/build-card.js --check        # report only
 *   node bin/build-card.js --html-only    # skip the rasteriser
 * ENV
 *   BROWSER=<path to msedge.exe|chrome.exe>
 */
'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const root = path.resolve(__dirname, '..');
const brand = path.join(root, 'assets', 'brand');
const outDir = path.join(brand, 'cards');
const check = process.argv.includes('--check');
const htmlOnly = process.argv.includes('--html-only');

/* The version has one source of truth: lib/Config.php. Reading it here keeps the
 * card from advertising a release the service is not answering for. */
const configSource = fs.readFileSync(path.join(root, 'lib', 'Config.php'), 'utf8');
const versionMatch = configSource.match(/'version'\s*=>\s*'([^']+)'/);
const serviceVersion = versionMatch ? versionMatch[1] : '0.0.0';

/* ---------------------------------------------------------------------------
 * Copy. One card says three things: what it is called, what it does, where it
 * lives. The version is the fourth line because an API card that does not say
 * which version it is answering for is a card that ages badly.
 * ------------------------------------------------------------------------- */
const CARDS = {
  zh: {
    file: 'card-zh.html',
    png: 'card-zh-1200x675.png',
    lang: 'zh-Hans',
    title: 'HAM Service Network (Satellite) · 名片',
    name: 'HAM Service Network (Satellite)',
    tagline: ['把 CelesTrak、AMSAT 与 SatNOGS 三源合并去重，', '按 OMM、TLE 或 CSV 输出轨道数据，', '卫星、发射机与运行状态一并提供。'],
    url: 'satellite.api.authskin.xyz',
    version: 'v' + serviceVersion,
    note: '卫星轨道与元数据接口 · Alpha 开放测试',
    /* What one can actually call, which is the question a card handed to another
     * engineer should answer without a follow-up message. Paths are verified
     * against the router; the note says what the path returns. */
    spec: [
      ['轨道流', '/v1/soi', 'OMM / TLE / CSV'],
      ['卫星', '/v1/satellites', '目录与发射'],
      ['发射机', '/v1/transmitters', 'SatNOGS 转发器'],
      ['AMSAT', '/v1/amsat/*', '原样直通'],
      ['运行状态', '/v1/health', '新鲜度与缓存'],
    ],
  },
  en: {
    file: 'card-en.html',
    png: 'card-en-1200x675.png',
    lang: 'en',
    title: 'HAM Service Network (Satellite) · card',
    name: 'HAM Service Network (Satellite)',
    tagline: ['One orbit feed from CelesTrak, AMSAT and SatNOGS,', 'de-duplicated and served as OMM, TLE or CSV;', 'satellites, transmitters and health alongside.'],
    url: 'satellite.api.authskin.xyz',
    version: 'v' + serviceVersion,
    note: 'Satellite orbit and metadata API · Alpha open test',
    spec: [
      ['Orbit feed', '/v1/soi', 'OMM / TLE / CSV'],
      ['Satellites', '/v1/satellites', 'catalogue'],
      ['Transmitters', '/v1/transmitters', 'SatNOGS'],
      ['AMSAT', '/v1/amsat/*', 'passthrough'],
      ['Health', '/v1/health', 'freshness and cache'],
    ],
  },
};

/* --------------------------------------------------------------------------- */

function read(p) {
  return fs.readFileSync(path.join(root, p));
}

const fontB64 = read('assets/fonts/saira-var.woff2').toString('base64');
const markSvg = read('assets/brand/satapi-mark-animated.svg')
  .toString('utf8')
  .replace(/<\?xml[^>]*\?>\s*/g, '')
  .replace(/<!--[\s\S]*?-->\s*/g, '')
  .trim()
  // the generated file carries the brand classes; the card adds its own so the
  // sizing rule below lands on the element instead of on nothing
  .replace('class="satapi-mark satapi-mark--animated"',
           'class="satapi-mark satapi-mark--animated card__mark"');

/* The contour field, as the loading screen draws it: three loose lines, a hair of
 * ink. It is the one piece of texture on the card and it is static — the mark is
 * the only thing that moves. */
const contours = `
<svg class="card__contours" viewBox="0 0 1200 675" aria-hidden="true" preserveAspectRatio="xMidYMid slice">
  <g fill="none" stroke="currentColor" stroke-width="1">
    <path d="M-60 150C180 96 340 210 520 186S880 84 1270 150"/>
    <path d="M-60 196C190 140 350 256 530 232S890 128 1270 196"/>
    <path d="M-60 578C200 512 380 664 580 628S920 520 1270 588"/>
    <path d="M-60 624C210 556 390 710 590 674S930 566 1270 634"/>
  </g>
</svg>`;

function html(card) {
  const lines = card.tagline.map((l) => `<span>${l}</span>`).join('\n        ');
  const spec = card.spec.map((row) => `
            <dt>${row[0]}</dt>
            <dd><code>${row[1]}</code><span>${row[2]}</span></dd>`).join('');
  return `<!doctype html>
<html lang="${card.lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${card.title}</title>
<meta name="color-scheme" content="light">
<style>
  /* The card ships its own Latin face. Saira is the site's UI typeface; embedding it
     keeps the name identical on a machine that has never installed anything. */
  @font-face {
    font-family: 'Saira Card';
    src: url(data:font/woff2;base64,${fontB64}) format('woff2-variations');
    font-weight: 100 900;
    font-stretch: 50% 125%;
    font-display: block;
  }
  :root {
    --paper: #f3f6f8;
    --ink: #111619;
    --ink-2: #5a646e;
    --rule: #d8e0e6;
    --brand: #006e7d;
    --font-latin: 'Saira Card', system-ui, sans-serif;
  }
  * { box-sizing: border-box; }
  html, body { height: 100%; }
  body {
    margin: 0;
    display: grid;
    place-items: center;
    padding: 3vmin;
    background: #eceff2;
    color: var(--ink);
    font-family: var(--font-latin), 'Microsoft YaHei', 'PingFang SC', 'Noto Sans SC', sans-serif;
    -webkit-font-smoothing: antialiased;
  }
  /* Everything inside is sized in cqw, so the card is one object at any width and the
     PNG is the same drawing at exactly 1200px. */
  .card {
    position: relative;
    width: min(1200px, 94vw);
    aspect-ratio: 16 / 9;
    container-type: size;
    overflow: hidden;
    background: var(--paper);
    padding: 6.2cqw 6.6cqw;
    display: flex;
    flex-direction: column;
    /* Two blocks: who this is at the top, what it does and where it lives at the
       bottom. The gap between them is the card breathing, not a gap someone forgot
       to fill — which is why the content is grouped rather than left to flow. */
    justify-content: space-between;
  }
  .card__contours {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    color: var(--ink);
    opacity: 0.05;
    pointer-events: none;
  }
  /* The contour field is decoration: absolute, behind, and NOT a flex item — as a
     flow child it claimed the full card height and pushed everything to the floor. */
  .card__mark, .card__name, .card__note, .card__tagline, .card__spec, .card__foot {
    position: relative;
    z-index: 1;
  }
  .card__mark { width: 10.4cqw; height: 10.4cqw; display: block; }
  .card__head { display: flex; flex-direction: column; align-items: flex-start; }
  .card__name {
    margin: 2.6cqw 0 0;
    font-size: 3.55cqw;
    font-weight: 650;
    letter-spacing: -0.012em;
    line-height: 1.05;
  }
  .card__note {
    margin: 0.9cqw 0 0;
    font-size: 1.35cqw;
    font-weight: 500;
    letter-spacing: 0.14em;
    color: var(--brand);
  }
  /* What it does (left) and what you can call (right). Two blocks on one baseline,
     split by a hairline: the prose is the pitch, the list is the reference, and a
     reader who only wants the paths never has to read the sentence. */
  .card__cols {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: end;
    gap: 3.4cqw;
  }
  .card__tagline {
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 0.35cqw;
    font-size: 1.72cqw;
    line-height: 1.5;
    color: var(--ink-2);
    max-width: 44cqw;
  }
  .card__spec {
    margin: 0;
    padding-left: 3.2cqw;
    border-left: 1px solid var(--rule);
    display: grid;
    grid-template-columns: auto auto;
    align-items: baseline;
    column-gap: 1.7cqw;
    row-gap: 0.66cqw;
    font-size: 1.16cqw;
    line-height: 1.35;
  }
  .card__spec dt {
    color: var(--ink-2);
    font-weight: 500;
    letter-spacing: 0.03em;
    white-space: nowrap;
  }
  .card__spec dd {
    margin: 0;
    display: flex;
    align-items: baseline;
    gap: 1.2cqw;
    white-space: nowrap;
  }
  /* The path is the one thing on this card a reader copies by hand, so it is the
     only place inside the list with full ink weight. Saira has no mono cut; the
     slight tracking is what keeps a path from reading as prose. */
  .card__spec code {
    font: inherit;
    font-weight: 650;
    letter-spacing: 0.015em;
    color: var(--ink);
  }
  .card__spec span {
    color: var(--ink-2);
  }
  .card__foot {
    margin-top: 2.6cqw;
    padding-top: 1.5cqw;
    border-top: 1px solid var(--rule);
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 2cqw;
  }
  .card__url {
    font-size: 1.72cqw;
    font-weight: 550;
    letter-spacing: 0.01em;
    color: var(--brand);
    text-decoration: none;
  }
  .card__ver {
    font-size: 1.35cqw;
    letter-spacing: 0.06em;
    color: var(--ink-2);
    font-variant-numeric: tabular-nums;
  }

  /* One entrance: the mark draws, then the words arrive under it. Nothing repeats
     except the mark's own loop, which is the only thing that keeps moving. */
  .card__mark, .card__name, .card__note, .card__tagline, .card__spec, .card__foot {
    animation: card-in 620ms cubic-bezier(0.2, 0, 0, 1) both;
  }
  .card__name    { animation-delay: 90ms; }
  .card__note    { animation-delay: 140ms; }
  .card__tagline { animation-delay: 190ms; }
  .card__spec    { animation-delay: 220ms; }
  .card__foot    { animation-delay: 250ms; }
  @keyframes card-in {
    from { opacity: 0; transform: translateY(10px); }
    to   { opacity: 1; transform: translateY(0); }
  }
  @media (prefers-reduced-motion: reduce) {
    .card__mark, .card__name, .card__note, .card__tagline, .card__spec, .card__foot { animation: none; }
  }

  /* Stills: freeze at the finished frame. The mark's own styles live inside the
     inlined SVG, so the overrides have to out-specify them. */
  .card--still .trace { animation: none !important; stroke-dashoffset: 0 !important; opacity: 1 !important; }
  .card--still .sat   { animation: none !important; offset-distance: 100% !important; opacity: 1 !important; }
  .card--still .card__mark, .card--still .card__name, .card--still .card__note,
  .card--still .card__tagline, .card--still .card__spec, .card--still .card__foot { animation: none !important; }
  html.still, html.still body { background: transparent; padding: 0; }
  html.still .card { width: 1200px; height: 675px; }
</style>
</head>
<body>
  <article class="card">
    ${contours}
    <div class="card__head">
      ${markSvg}
      <h1 class="card__name">${card.name}</h1>
      <p class="card__note">${card.note}</p>
    </div>
    <div class="card__body">
      <div class="card__cols">
        <p class="card__tagline">
          ${lines}
        </p>
        <dl class="card__spec">${spec}
        </dl>
      </div>
      <div class="card__foot">
        <a class="card__url" href="https://${card.url}/">${card.url}</a>
        <span class="card__ver">${card.version}</span>
      </div>
    </div>
  </article>
<script>
  // ?still=1 renders the finished frame for the PNG: no animation, exact 1200x675.
  if (new URLSearchParams(location.search).has('still')) {
    document.documentElement.classList.add('still');
    document.querySelector('.card').classList.add('card--still');
  }
</script>
</body>
</html>
`;
}

/* --------------------------------------------------------------------------- */

function browserPath() {
  if (process.env.BROWSER) return process.env.BROWSER;
  return [
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
  ].find((p) => fs.existsSync(p)) || null;
}

function rasterise(htmlPath, pngPath) {
  const browser = browserPath();
  if (!browser) throw new Error('No Chromium-based browser found. Set BROWSER=<path>.');
  execFileSync(browser, [
    '--headless=new',
    '--disable-gpu',
    '--no-sandbox',
    '--hide-scrollbars',
    '--force-device-scale-factor=2',
    '--window-size=1200,675',
    '--virtual-time-budget=2500',
    '--default-background-color=00000000',
    '--screenshot=' + pngPath,
    'file:///' + htmlPath.replace(/\\/g, '/') + '?still=1',
  ], { stdio: 'ignore' });
  if (!fs.existsSync(pngPath)) throw new Error('renderer produced no output for ' + pngPath);
}

function main() {
  fs.mkdirSync(outDir, { recursive: true });
  for (const [key, card] of Object.entries(CARDS)) {
    const target = path.join(outDir, card.file);
    const content = html(card);
    if (check) {
      console.log('would write ' + card.file + ' (' + content.length + ' bytes)');
    } else {
      fs.writeFileSync(target, content, 'utf8');
      console.log('wrote ' + card.file + ' (' + content.length + ' bytes)');
    }
    if (htmlOnly || check) continue;
    const png = path.join(outDir, card.png);
    rasterise(target, png);
    console.log('wrote ' + card.png + ' (' + fs.statSync(png).size + ' bytes)');
  }
}

main();
