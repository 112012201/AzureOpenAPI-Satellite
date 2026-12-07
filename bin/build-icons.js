/*
 * Rasterise the brand masters into the PNGs the site and the OS actually use.
 *
 * WHY THIS EXISTS
 *   Before this file the repository had two drawings of the same logo: the header
 *   drew a planet-and-ring inline in partials/page-home.php, and this script drew
 *   a gradient tile with a violet dot. They never matched. Now every pixel comes
 *   from assets/brand/*.svg, which bin/build-brand.py generates from one geometry.
 *   If the mark changes, it changes there and everything below follows.
 *
 * NO IMAGE LIBRARY
 *   Inline SVG is rendered in a throwaway HTML page and screenshotted by headless
 *   Edge/Chrome at the target pixel size. That keeps the repository free of sharp,
 *   canvas or ImageMagick. Rendering the SVG inline (rather than through <img>) is
 *   deliberate: the mono variant paints with currentColor and is knocked out with a
 *   mask, which only resolves inside a document that can give it a colour.
 *
 * USAGE
 *   node bin/build-icons.js            # write everything
 *   node bin/build-icons.js --check    # report only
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
const pngDir = path.join(brand, 'png');
const check = process.argv.includes('--check');

/* The tile occupies 58 of the 64 viewBox units, so a full-bleed icon has to be
   scaled by 64/58 to push the transparent margin outside the canvas. */
const TILE_RATIO = 64 / 58;
/* Maskable icons keep their content inside the middle 80% circle; 0.62 is
   comfortably inside it. */
const MASKABLE_SCALE = 0.62;

const TILE = '#006E7D';

/* ---------- reading the masters ---------- */

function svgSource(file) {
  let s = fs.readFileSync(path.join(brand, file), 'utf8');
  const w = parseFloat((s.match(/\swidth="([\d.]+)"/) || [])[1]);
  const h = parseFloat((s.match(/\sheight="([\d.]+)"/) || [])[1]);
  s = s.replace(/<\?xml[^>]*\?>\s*/g, '').replace(/<!--[\s\S]*?-->\s*/g, '');
  return { markup: s.trim(), ratio: h / w };
}

/* ---------- one screenshot per raster ---------- */

function browserPath() {
  if (process.env.BROWSER) return process.env.BROWSER;
  const candidates = [
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    '/usr/bin/chromium-browser',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
  ];
  return candidates.find((c) => fs.existsSync(c)) || null;
}

const browser = browserPath();
if (!browser) {
  console.error('No Chromium-based browser found. Set BROWSER=<path> and re-run.');
  process.exit(1);
}

/**
 * @param {{markup:string}} svg     inline SVG (already stripped of its prolog)
 * @param {number} width            canvas width in px
 * @param {number} height           canvas height in px
 * @param {object} opts
 * @param {string} [opts.background] CSS colour; omitted = transparent canvas
 * @param {number} [opts.inset]     scale factor applied to the SVG (1 = as drawn)
 * @param {string} [opts.color]     colour fed to currentColor
 */
function render(svg, width, height, opts = {}) {
  const { background, inset = 1, color = '#000' } = opts;
  const w = Math.round(width);
  const h = Math.round(height);
  const inner = svg.markup
    .replace('<svg ', '<svg style="color:' + color + '" ')
    .replace(/\swidth="[^"]*"/, ' width="' + Math.round(w * inset) + '"')
    .replace(/\sheight="[^"]*"/, ' height="' + Math.round(h * inset) + '"');

  const html = `<!doctype html><html><head><meta charset="utf-8"><style>
html,body{margin:0;padding:0;width:${w}px;height:${h}px;overflow:hidden;
  background:${background || 'transparent'};
  display:flex;align-items:center;justify-content:center}
svg{display:block}
</style></head><body>${inner}</body></html>`;

  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'satapi-brand-'));
  const page = path.join(dir, 'r.html');
  const out = path.join(dir, 'r.png');
  fs.writeFileSync(page, html);

  const args = [
    '--headless=new',
    '--disable-gpu',
    '--no-sandbox',
    '--hide-scrollbars',
    '--force-device-scale-factor=1',
    '--window-size=' + w + ',' + h,
    '--screenshot=' + out,
    'file:///' + page.replace(/\\/g, '/'),
  ];
  // A transparent canvas is the default for every icon that is not a maskable
  // one; without this flag Chrome paints white behind the page.
  if (!background) args.unshift('--default-background-color=00000000');

  execFileSync(browser, args, { stdio: 'ignore' });
  const buf = fs.readFileSync(out);
  fs.rmSync(dir, { recursive: true, force: true });
  return buf;
}

function write(target, buf) {
  if (check) {
    console.log('would write ' + path.relative(root, target) + ' (' + buf.length + ' bytes)');
    return;
  }
  fs.mkdirSync(path.dirname(target), { recursive: true });
  fs.writeFileSync(target, buf);
  console.log('wrote ' + path.relative(root, target) + ' (' + buf.length + ' bytes)');
}

/* ---------- the icon set the browser and the OS ask for ---------- */

const markLight = svgSource('satapi-mark.svg');
const markDark = svgSource('satapi-mark-dark.svg');
const markMono = svgSource('satapi-mark-mono.svg');
const markInverse = svgSource('satapi-mark-inverse.svg');
const lockup = svgSource('satapi-lockup.svg');
const lockupDark = svgSource('satapi-lockup-dark.svg');
const shortLockup = svgSource('satapi-short.svg');
const wordmark = svgSource('satapi-wordmark.svg');
const social = svgSource('satapi-social-card.svg');

const jobs = [
  /* Favicons: the tile as drawn, with its transparent margin kept. */
  { file: 'favicon-16x16.png', svg: markLight, w: 16, h: 16 },
  { file: 'favicon-32x32.png', svg: markLight, w: 32, h: 32 },
  { file: 'favicon-48x48.png', svg: markLight, w: 48, h: 48 },

  /* Icons the OS masks itself: full bleed, no transparent margin. */
  { file: 'apple-touch-icon.png', svg: markLight, w: 180, h: 180, inset: TILE_RATIO },
  { file: 'icon-192.png', svg: markLight, w: 192, h: 192, inset: TILE_RATIO },
  { file: 'icon-512.png', svg: markLight, w: 512, h: 512, inset: TILE_RATIO },

  /* Maskable: the inverse mark on a solid brand field — the field IS the tile's
     colour, so the mark has to be the one drawn for that surface. */
  { file: 'icon-maskable-192.png', svg: markInverse, w: 192, h: 192, inset: MASKABLE_SCALE, background: TILE },
  { file: 'icon-maskable-512.png', svg: markInverse, w: 512, h: 512, inset: MASKABLE_SCALE, background: TILE },
];

/* The delivered PNG set: the ones a person actually opens in a design tool. */
const deliveries = [
  { file: 'png/satapi-mark-256.png', svg: markLight, w: 256, h: 256 },
  { file: 'png/satapi-mark-512.png', svg: markLight, w: 512, h: 512 },
  { file: 'png/satapi-mark-1024.png', svg: markLight, w: 1024, h: 1024 },
  { file: 'png/satapi-mark-dark-512.png', svg: markDark, w: 512, h: 512 },
  { file: 'png/satapi-mark-mono-512.png', svg: markMono, w: 512, h: 512, color: TILE },
  { file: 'png/satapi-lockup-2400.png', svg: lockup, w: 2400, h: Math.round(2400 * lockup.ratio) },
  { file: 'png/satapi-lockup-dark-2400.png', svg: lockupDark, w: 2400, h: Math.round(2400 * lockupDark.ratio) },
  { file: 'png/satapi-short-1200.png', svg: shortLockup, w: 1200, h: Math.round(1200 * shortLockup.ratio) },
  { file: 'png/satapi-wordmark-2400.png', svg: wordmark, w: 2400, h: Math.round(2400 * wordmark.ratio) },
  { file: 'png/satapi-social-1200x630.png', svg: social, w: 1200, h: 630 },
];

for (const job of jobs) {
  const buf = render(job.svg, job.w, job.h, job);
  write(path.join(root, job.file), buf);
}

for (const job of deliveries) {
  const buf = render(job.svg, job.w, job.h, job);
  write(path.join(brand, job.file), buf);
}

/* favicon.ico is assembled by its own script so the ICO container format lives
   in one place; run it here so `node bin/build-icons.js` still produces
   everything in one command. */
if (!check) {
  execFileSync(process.execPath, [path.join(__dirname, 'build-favicon.js')], { stdio: 'inherit' });
}
