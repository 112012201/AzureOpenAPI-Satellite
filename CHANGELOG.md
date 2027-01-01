# Changelog

All notable changes to this project are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The suffix after `+` is build metadata (`3.4.0+ra` is release `3.4.0`); anything
after `-` would be a pre-release. `_Alpha_<build>` marks the separate Alpha open-test
channel and is not compared as a SemVer release.

## [5.2.3_ca] — 2027-01-01

### Changed

- AMSAT orbit source switched from the Daily TLE file to the AMSAT General
  Perturbations OMM/XML feed
  (`https://orbdata.amsat.org/gpdata/AMSAT-GeneralPerturbations.xml`), still with a
  12h TTL and SpaceTrack 3LE fallback.
- Node latency routing on `sat.hamservice.net` now probes and switches to the
  effective node targets (`endpoints.registry.*.target`), bypassing the `sat-*` 302
  redirect (its non-CORS response made every node probe fail from the primary
  host), uses the light `/v1/health` endpoint, and only suggests a switch when the
  gain is at least 15% and 30 ms.
- `Repository::parseBody` keeps SpaceTrack's 3LE fallback parseable for a source
  whose primary parser is OMM/XML.

### Fixed

- Node switch tip no longer always reports the primary host as fastest on
  `sat.hamservice.net`.

## [Unreleased] — 2026-12-25

### Added

- New primary hostname `sat.hamservice.net` (TLS, served directly by the origin),
  with four registered node aliases: `sat-edge` (EdgeOne), `sat-tcdn` (Tencent
  Cloud standard CDN), `sat-anycdn` (AnyCDN) and `sat-source` (origin). Legacy
  `*.authskin.xyz` hostnames remain aliases.
- Brand alias **HAM Service Network (Satellite)** in the site header/footer, docs
  header, schema.org `alternateName`, README and OpenAPI (`info.title` and
  `info.x-aka`). API `meta.service` keeps its original value.
- OpenAPI servers now cover `sat.hamservice.net`, all four nodes, and the
  previously omitted Tencent Cloud standard CDN node.
- Bilingual 2026-12-25 announcement for the hostname, brand change and temporary 302 node entry.

### Changed

- Canonical host, OpenAPI homepage/docs links, sitemap, robots, IndexNow,
  WebSocket and user-agent URLs now use `sat.hamservice.net`.
- The host table resolves the new primary hostnames and the old `authskin.xyz`
  aliases, so previous addresses stay functional.
- The four node aliases are wired to the origin with server-side 302 redirects to
  their existing authskin.xyz node domains. `sat-edge`, `sat-tcdn` and `sat-anycdn`
  now point at the origin by A record; `sat-source` uses the existing origin
  hostname. Direct CDN domain registration and the unified `Host: sat.hamservice.net`
  origin switch are deferred.

## [5.2.2_Alpha_01ca] — 2026-12-19

### Changed

- Node latency tip motion refined: entry is now the exact reverse of exit over
  400ms — the primary-colour card fades in fast (100ms), then the colour sweeps
  right to left (300ms) to reveal the content. Exit sweeps the colour left to
  right over the content (300ms), then quickly fades out the whole card (100ms).
  This removes the old blank-card flash after the wipe filled.
- EdgeOne statistics now query the real zone `zone-3olyyikvatea` and filter the
  L7/origin-pull metrics by `satellite.api.authskin.xyz`; the placeholder
  `zone-b` and unfiltered zone totals were the reason EdgeOne showed no data.
- AnyCDN / scdn.io: added a CDNFly v1 adapter (`AnyCdn`). Authentication uses
  the panel account API key (`api-key` / `api-secret`); metrics come from
  `GET /v1/monitor/site/realtime` (`req`, `traffic`, `backend-traffic`). Now
  live with the account API key in `conf/cdn.php`'s `anycdn` block.
- Homepage layout: the `今日概览` + node panel moved out of the hero's right
  column to a full-width panel directly below the hero grid (still below the
  `/v1/health` box). The previously empty lower-left hero area is gone; the five
  daily metrics flow into a single row on desktop and wrap to two columns below
  900px.
- Announcement and cookie dialogs now use a vertical version of the node-tip
  motion: a 120ms fade-up from below, then a 300ms primary-colour wipe reveals
  the content; closing is the exact reverse (300ms cover sweep, then a 120ms
  fade/sink). Oversized content is split into viewport-fitting pages with
  vertical page-turn animation; dialogs use `100dvh` and safe-area padding so
  they stay inside mobile browser viewports.
- Fixed the announcement pager display and false trigger: its `aria-label` uses
  plain translated text (not multi-locale `<span>` markup, which leaked as
  `弹窗分页">`), announcement click handlers bind only to real buttons rather
  than the panel's `data-anm-ack` attribute (so “下一页” no longer bubbles into
  `acknowledge()` and starts the exit wipe after the page text changes), and
  heading blocks stay grouped with the following content so no page ends on an
  orphaned heading.
- Added `WorkerFlow` (`.github/workflows/workerflow.yml`) and
  `bin/security-scan.py` — scans every tracked file for credentials/secrets,
  forbidden local config files, plaintext media/archives and unsafe workflow
  patterns on PRs, main pushes and manual dispatch.
- Added `CONTRIBUTING.md` and `.github/PULL_REQUEST_TEMPLATE.md` defining the
  PR-only flow and layered approvals (agent + WorkerFlow/CI for small/medium;
  plus human approval for large changes). New commits use PR requester
  `AZUREGRP` instead of `DSH Agent`.
- CI hardened with read-only permissions, `workflow_dispatch`, and a
  `node --check` syntax step for browser scripts.

## [5.2.2_Alpha_01ca] — 2026-12-18

### Added

- **Node latency card motion.** The top-right node tip now slides in from the
  right on entry and leaves with a left-to-right accent wipe (green wipe for the
  best-node state), mirroring the NVIDIA App notification; `prefers-reduced-motion`
  disables the motion.
- **SSL/TLS footer claim.** The home, static-home and docs footers box `SSL/TLS`,
  `Let's Encrypt` (letsencrypt.org) and `TrustAsia` (trustasia.com), with the
  provider names highlighted and linked in a new tab.
- **Today's stats panel** below the live `/v1/health` box: accepted visits,
  cached dataset bytes, PoW verifications, total inbound/outbound traffic,
  forwarding state, per-node inbound/outbound traffic and the total. The status
  board gains a matching **Nodes** section with state, live browser latency,
  requests and traffic.
- **CDN statistics backend** (`CdnStats`, `TencentCloud`): EdgeOne
  `DescribeTimingL7AnalysisData` / `DescribeTimingL7OriginPullData` and Tencent
  Cloud CDN `DescribeCdnData` / `DescribeOriginData`, cached in
  `data/state/cdn-stats.json` by `php index.php cdnstats` (cron every 5 minutes).
  Credentials go in `conf/cdn.php` (0600, gitignored) or `TENCENTCLOUD_*` env;
  missing credentials/AnyCDN API show "not configured/—" instead of invented
  numbers. Forwarding state is computed from server health probes; an external
  monitor can mark the origin down in `data/state/forwarding.json`.
- **Extended nginx traffic log** for the origin node (`satapi-traffic.log`,
  `time_iso8601|host|method|uri|status|request_length|bytes_sent`); PoW
  successes and today's cached dataset bytes are counted locally.

### Fixed

- **Docs on `satellite.cdn.authskin.xyz`.** Nginx anti-hotlink `valid_referers`
  did not list the Tencent CDN host, so browser requests carrying that Referer
  got 404 for `swagger-ui-bundle.js` / `swagger-ui.css` and the page fell back
  to "reference unavailable". The host is now whitelisted.
- **Duplicate CORS header broken cross-node probes.** The panel's Lua
  `access_control` added `Access-Control-Allow-Origin` on every request with an
  Origin while the PHP app also emitted it; browsers reject duplicate ACAO, so
  probing EdgeOne/Tencent from another node failed. Lua now handles only OPTIONS
  preflight; the app's single ACAO covers normal responses.

### Added

- **Footer claims and virtual ICP.** The home, static-home and docs footers now
  state that some nodes support IPv6, some have post-quantum encryption enabled,
  and the site balances load and latency across domains. `IPv6` is a green
  outlined badge linking to an IPv6 test; `后量子加密` is an outlined badge
  linking to the NIST PQC project page; the virtual ICP filing
  `萌ICP备20260750号` links to icp.gov.moe. Copy is provided in zh-Hans, zh-Hant
  and en; all links open in a new tab with `noopener noreferrer`.
- **Node latency tip.** Every shell page probes `GET /v1/soi/omm` on all CDN
  endpoints plus the current host, measures time to response headers (body
  cancelled), then shows a top-right card: if another CDN node is faster it
  offers "Switch node" (preserving path/query/hash) with Cancel; if the current
  node is fastest it says so and closes after 7 seconds. Cancel persists for the
  browser session; the direct origin is measured when current but not offered
  as a switch target. Hidden until boot/announcement/consent overlays clear.

## [5.2.2_Alpha_01ca] — 2026-12-17

**Alpha open test.** This build is published for open testing and may contain
defects, incomplete behaviour, data errors or breaking changes without notice. The
site now shows this risk notice and requires explicit agreement before entering the
protected pages.

### Added

- Alpha risk announcement (ZH/EN) with a required **Agree** action; refusing keeps
  the page behind the existing gate.
- Tencent Cloud standard CDN endpoint `satellite.cdn.authskin.xyz` (Zone D,
  `X-Cache-Lookup`), with cache rules following the origin `Cache-Control`.
- `RefreshState`/`DatasetStatus`: last refresh outcome persisted so failed pulls are
  visible as `ERROR/STALE`, `ERROR/MISSING`, `ERROR/REPLACE` or `ERROR`.

### Changed

- Service version is `5.2.2_Alpha_01ca`; cards, OpenAPI, README, deploy examples and
  tests follow the single source in `lib/Config.php`.
- Dataset list names follow the upstream (`celestrak_*`, `amsat_tle`, `satnogs_omm`,
  `oif_merged`); State values are upper case.
- SatNOGS orbit elements come from the OMM endpoint.
- Announcements no longer publish contact details; historical entries had their
  placeholder contact lines removed.

### Fixed

- **Loading overlay no longer completes when verification fails.** A failed
  proof-of-work check now stops the progress screen, shows the error and waits for
  the visitor to retry; the page is revealed only after verification succeeds. The
  "continue without verifying" controls were removed from the overlay and `/verify`.
- `ERROR/REPLACE` expires with the replacement window (CelesTrak cooldown) instead
  of sticking after the cache is fresh again.
- Warmup checks hourly and only fetches sources whose TTL expired; the panel wrapper
  propagates the real exit status.

## [5.2.1+hotfix1] — 2026-12-11

Patch release for the Space-Track API-compliance incident, plus two fixes found
on the way there. `+hotfix1` is build metadata, so this is release `5.2.1`.

### Fixed

- **Upstream API compliance.** Space-Track suspended the account on 2026-12-11
  because the gp class was queried more than once per hour. Three of our own
  behaviours caused it: the panel cron ran warmup hourly (`2 */1 * * *`) and
  `Repository::refresh` forced every source; the fallback split a NORAD list into
  chunks of 30 and issued one GP request per chunk (up to seven per run); and
  nothing stored the GP response, so every stale refresh repeated it. `refresh`
  now fills only what is past its TTL (`reload` remains the manual force), the
  schedule is `12 */6 * * *`, and `SatApi\Data\SpacetrackGp` allows one combined
  GP query per hour, only at 5-25/35-55 minutes past the hour, with the response
  kept in a local snapshot for six hours. A failure backs off for 15 minutes, or
  six hours on 401/403.
- `bin/ws-server.php` read 7.4 MB of JSON through Redis every second to report a
  cache size and age. It now reads the envelope's metadata line
  (`GETRANGE key 0 1023`): measured loopback traffic fell from 31 MB/5 s to
  353 KB/5 s and the daemon's CPU from 6.1% to 0.8%.
- The pre-answer loading screen measured page age instead of request time: the
  elapsed timer was set once at load, so a retry ten minutes later reported
  ~600000 ms. It now restarts on every attempt.

## [Unreleased]

### Security

- The proof-of-work gate that protects `/media-key` could not fail. Three defects
  had stacked: the verify URL was derived from `service.homepage` — the marketing
  site, which answers 404 for `/cap/siteverify`; `Pow::verify()` treated every
  non-2xx as "the service is unreachable" and fell open, while Cap answers each
  rejection with a 4xx (400 malformed, 404 unknown key or consumed token, 403 wrong
  secret or expired), so every invalid token was upgraded to a session; and
  `assets/consent.js` base64url-wrapped the token while nothing unwrapped it, so Cap
  never saw the three colon-separated parts it splits on. One unauthenticated request
  returned the media decryption key. `pow.verify_url` (or `SATAPI_POW_VERIFY_URL`)
  now names the service and keeps the old derivation as the fallback, fail-open is
  restricted to a transport failure or a 5xx, and `Pow::tokenFromWire()` accepts both
  the raw and the wrapped token so a browser holding the cached script keeps working.
- `/verify?return=` rejects a backslash. Browsers resolve `/\evil.example` to
  `//evil.example`, so the value passed the "exactly one leading slash" test and left
  the site through the 302, the `<a href>` fallback and `consent.js` alike.

### Added

- The connection strip folds. It carries an arrow, opens as a native `<details>`
  (so it works with no JavaScript), and remembers the visitor's last choice. Inside
  are the six facts: connection node (the visitor's address and, on an edge address,
  the edge's egress — both with 归属地 and operator), allocation zone (DIR · Zone A,
  EdgeOne · Zone B, AnyCDN · Zone C), cache (edge, origin, browser), HTTP level, the
  encrypted transport, and the negotiated cipher suite, with a post-quantum tag when
  the key-exchange group is a hybrid such as X25519MLKEM768.
- `lib/Support/IpGeo.php`: an offline ip2region reader covering IPv4 and IPv6, with
  no service call and no dependency. `data/ip2region_v{4,6}.xdb` ship with the
  deployment (gitignored) — the visitor's own address already resolves as IPv6 from
  a mainland mobile network, so an IPv4-only table answered "unknown" for exactly
  the people the strip is for.
- `lib/Support/ConnectionFacts.php` and `Request::server()`, which keep three things
  apart: the visitor's address versus the socket peer, the leg nginx terminated
  versus the browser's own, and the zone (from the hostname) versus anything a
  header claims.
- `conf/nginx-tls-params.conf`: the four `fastcgi_param` lines the strip needs.
  They belong in `/www/server/nginx/conf/fastcgi.conf`, not in the site's extension
  directory — nginx discards the inherited `fastcgi_param` set the moment the PHP
  location declares one of its own, which `enable-php-84.conf` does.

### Changed

- The landing page describes the API that exists. All 19 references to `/v1/tle`
  are gone (`/v1/soi`, with the format as a path segment where it was a query
  parameter), the hero title and lede are rewritten around the four families, and
  the response example is a real OMM record instead of a `meta`/`data` envelope the
  merged feed never sends. `llms.txt` and `llms-full.txt` follow.
- The loading screen's readout stops before the bottom-right mark instead of
  travelling through it. Measured at 492px: the readout entered the corner group's
  column from 50% and sat on the mark and the tagline by 60%; the travel limit is
  now the corner's own left edge, recomputed once webfonts settle (a swap moved the
  mark ~5px and left an 11px gap where 16 was intended).

- A live status board. `/v1/status` (and its `/status` alias) now opens a WebSocket
  — `bin/ws-server.php`, run by `deploy/satapi-ws.service` and published through
  nginx at `/ws` — and repaints every second: request totals, errors, average
  latency, bytes served, per-dataset cache age, per-source upstream latency, and a
  60-second request pulse drawn as it happens. The full health document arrives every
  tenth second; between those the cheap aggregate carries the last verdict forward,
  so the board never invents one. If the socket cannot be opened the page polls
  `/v1/health` every five seconds and says so.
- `Metrics::reload()`, because a daemon that boots once and samples forever would
  otherwise broadcast the counters it started with.
- The loading screen draws the site's own mark, animated: the pass is drawn from the
  tail while the satellite rides its head, so the mark and the percentage say the
  same thing. It replaces a placeholder — a 26px square with a diagonal line inside a
  96px frame that had nothing to do with the brand.
- `satapi-mark-animated.svg` in `assets/brand/`, the same drawing as a standalone
  file for anything that is not the loading screen.
- A visiting card, Simplified Chinese and English, each one self-contained HTML file
  with the Saira webfont and the animated mark inlined, plus a 2400×1350 PNG of each.
- `bin/build-brand-kit.py`: assembles `dist/satapi-brand-kit/` and its zip — logo,
  icons and cards in one hand-off folder.
- A brand system, generated from one geometry. `bin/build-brand.py` draws the
  mark (a chamfered tile holding one satellite pass) and sets the wordmark in
  Saira Variable — the site's own Latin face — converted to outlines, then writes
  nine SVG masters into `assets/brand/`: mark (light, dark, mono, inverse), three
  lockups, the short `SatAPI` lockup, the wordmark alone, and a 1200×630 share
  card. `bin/build-icons.js` rasterises those same files into every PNG the
  browser and the OS ask for, plus a 1200×630 fallback for link previews.
- `favicon-48x48.png` and `icon-maskable-{192,512}.png`, and the manifest now
  points maskable entries at files that are actually drawn for masking.
- NORAD mirroring (`TleAlias`): `data/tle-alias.txt` declares "this satellite is
  also published as that catalogue number", one mapping per line. `php index.php
  alias` compiles it into `data/tle-alias.json` — the only file the pipeline
  reads — and `?norad=` finds the mirror like any real record. A mirror copies
  the record and changes only the catalogue number (name, both element lines and
  the carried OMM stay verbatim); the mod-10 checksum is recomputed, because a
  renumbered TLE with a stale checksum is rejected by most clients.
- Mirroring runs inside `Prepared::build()`, after cleaning and before the
  snapshot is written, so all seven output formats and the single-satellite
  filter see the same set. The compiled file's fingerprint is part of the
  prepared-snapshot key, so editing the map invalidates the snapshot by itself.
- An occupied target is never overwritten silently: compile stops and asks, and
  in a non-interactive context it errors and writes nothing unless the line ends
  with `!` or `--overwrite` is passed. Counters `alias_mirrored`,
  `alias_overwritten`, `alias_conflict`, `alias_unmatched` and `alias_invalid`
  are published in the reload report.
- Structured output marks a mirror (`alias_of` in JSON/OMM, `ALIAS_OF` in KVN,
  `aliasOf` attribute in XML); TLE text carries no marker (fixed-width) and CSV
  gains no column.

### Changed

- The status board was rebuilt on the site's own stylesheets. It used to be a
  self-contained document with its own palette, rounded cards, drop shadows and
  tracked-out uppercase labels — the default shape of a status page, and a different
  product from the site it reports on. It now shares tokens, type and the
  square/hairline language with every other page, and keeps its own layer only for
  the board's layout.
- The loading screen's backdrop paints again. `.boot__bg` had no `position` and no
  size, so as an empty grid item it measured 0×0 and every contour and gradient in
  the rule went with it: the overlay has been a flat block of ink. Measured on the
  live page before the fix — `w=0 h=0 position=static`.
- The backdrop now comes into focus as the load proceeds: `blur(10px)` at 0%, sharp
  from 90% on, in eight steps rather than every frame (changing a blur radius
  re-rasterises the whole layer; the old comment records p95 216ms when this followed
  the count continuously). Reduced motion gets the sharp picture immediately.
- The 404 index points at `/v1/soi` instead of the deprecated `/v1/tle`.
- The loading screen's mark and tagline moved out of the centre and into the
  bottom-right corner, diagonally opposite the progress rail. The two decorations
  that used to sit between them (the filled deco plate and the pair of triangle
  glyphs) are gone: in a corner they crowded the safe area, and the mark now carries
  that job alone.
- The overlay is dark in every theme, so it now pins its own accent
  (`--boot-signal`, the dark-theme cyan) instead of inheriting `--primary` from the
  page. In the light theme the 67% readout and the rail were a dark teal on
  near-black — measurable, and wrong. The mark inherits the same fix.
- `/docs` wears the brand mark instead of a generic sun-and-rays glyph, so the
  reference page and the landing page read as the same product.
- The favicon, the manifest icons and the header mark are one drawing. They used
  to be two: the header drew a planet with a ring inline in
  `partials/page-home.php`, while `bin/build-icons.js` drew a gradient tile with
  a violet dot, so the tab icon never matched the page.
- The satellite dot is the only second colour in the system, and it takes
  `--accent-2` rather than a raw violet, so the icon files and the header cannot
  drift apart.
- Every HTML entry point (`/`, `/docs`, `/privacy`, `/terms`, the 404 and the
  error page) advertises the SVG icon first, then the ICO with all three sizes.
- When no film is configured the link preview falls back to the 1200×630 brand
  card instead of the 512×512 app icon, which every wide preview letterboxed.

### Fixed

- The live metrics feed reported every cache as `stale` while `/v1/health` reported
  the same files `fresh`. `Store::readRaw()` memoises envelopes "per request" — true
  for a PHP-FPM worker, false for `bin/ws-server.php`, which lives for weeks: it went
  on broadcasting the envelopes it read at boot, `stored_at` included, so the status
  board aged them past their TTL on screen and the overall verdict drifted to
  `degraded`. Measured 2026-12-08: the feed was exactly 86401 s behind on all six
  rows, and `/v1/health` was `ok` at the same moment. `Store::forget()` drops the
  memo; the daemon calls it before every sample.
- The first-screen video kept the height it had before the connection strip was
  folded open or shut. The band is sized `100svh - var(--film-top)`, measured from
  where the band actually starts — and a `<details>` opening above it is a layout
  change, not a resize, so nothing re-measured it: opening the panel left the band
  too tall (its bottom edge, and the scroll hint on it, below the fold), closing it
  left the video short of the screen. `assets/film.js` now watches the document with
  a `ResizeObserver`, so any strip above the band — the notice, the announcement
  bar, one added later — re-measures it.
- The connection strip's three notices are one sentence each, in all three locales.
  They had grown into paragraphs, which is what made the strip tall enough for the
  problem above to be visible in the first place.
- Language no longer follows the client address. It used to be
  mainland → zh-Hans, Hong Kong/Macao/Taiwan → zh-Hant, elsewhere → en-US/en-GB,
  while the URL stayed `/` — state a shared cache cannot key on. On the EdgeOne
  address an edge copy of the English document was served to mainland visitors
  (measured 2026-12-06: same zh-CN client, `GET /` → `eo-cache-status HIT`,
  `x-region intl`, `lang=en-US`, `public, s-maxage=600`; `GET /?x=<ts>` → `MISS`,
  `x-region cn`, `lang=zh-Hans`, `no-store`). The report was "the EdgeOne address
  shows zh-CN visitors en-US and en-GB".
  Now `?lang=` > cookie > **zh-Hans**, and a first visit is switched client-side
  from `navigator.languages` (`assets/consent.js`). The zone still limits which
  languages the switcher offers and still decides jurisdiction in `Legal`.
- HTML documents are never shared-cacheable: `Home`, `Docs` and `Legal` all send
  `Cache-Control: no-store`. A cache that cannot key on the address (or on
  `Vary: Accept-Language`, which edge caches here demonstrably ignored) must not
  store a document whose bytes depend on one. Static assets stay edge-cached.
- The meta description, `og:description`, `<title>` and `og:locale` on the
  canonical `/` are now Simplified Chinese for every visitor, so a crawler that
  sends no `Accept-Language`, or whose address lands in the Hong Kong/Taiwan
  table, can no longer index the Traditional text.
- `theme.greeting.christmas` said 圣诞节快乐！ / 聖誕節快樂！ while the badge and
  the music rotation say 圣诞快乐！ / 聖誕快樂！ — the same rule the table's own
  comment states ("theme.name.* and theme.greeting.* say the same thing in a
  given language"). Aligned, which the locale change surfaced.

## [5.2.0] — 2026-12-05

### Added

- Self-hosted type stack: HarmonyOS Sans for Latin body/headings (400 and 700),
  USA Highway Gothic in three widths via `font-stretch` (87.5% / 100% / 112.5%),
  replacing the system-only stack. Both faces ship from `assets/fonts/`.
- HarmonyOS Sans SC split into 12 `unicode-range` chunks plus a punctuation
  slice. The face is 8.4 MB; a page now downloads only the slices its glyphs
  live in (206–354 KB each, typically one or two).
- Boot screen: contour-line backdrop, portrait layout at ≤640 px (rail turns
  horizontal at the bottom, readout above it), and a readout that moves in three
  stages — stop, follow, stop.

### Changed

- The boot guard is released when the exit animation starts rather than when the
  overlay is removed, so the page fades in instead of cutting over a black frame.
- Cached assets are versioned by content hash; the service worker keeps scripts
  network-first and matches assets with their `?v=` query.
- Ops: the warmup task moved out of cron into the BaoTa panel and is invoked as
  `bash …/bin/warmup.sh --quiet`. The script now streams CLI output, logs a
  heartbeat while it runs, caps the run with `timeout 900`, validates `--target`
  against the CLI whitelist and self-heals a stripped `+x` bit.
- Announcement board: retired the 3.2.12, 3.6.0, domain-migration, AMSAT-API and
  keychain notices, and added `content/announcements/_template.md` as a
  reference. It carries `draft: true`, so it never reaches the published board.

### Fixed

- Boot backdrop performance: the blurred layer no longer animates `blur()` or
  `background-position`, and the readout no longer reads `offsetWidth` /
  `offsetHeight` every tick. p95 frame time fell from 216–350 ms to 33–50 ms.
- Portrait readout no longer overlaps the loading bar (`--sp-5` was undefined in
  the shared stylesheet, which made the `calc()` invalid).
- An unclosed `@media (prefers-reduced-motion)` block was swallowing every rule
  after it, including the whole portrait layout.

## [5.1.0] — 2026-12-05

### Fixed

- `/v1/meta` leaked raw regex into its endpoint index: `patternToPath()` only
  rewrote one hardcoded alternation, so `/v1/amsat/(?<document>[a-z][a-z-]*` and
  `/v1/(?i:soi|eoi|esoi)(?:/…)` were published verbatim. Named groups now become
  `{placeholders}` and the modern route carries an explicit `/v1/{prefix}` hint.
- `/v1/meta` now marks the `/v1/tle*` entries with `deprecated`, `sunset` and
  `successor` instead of presenting them as peers of `/v1/soi`.
- OpenAPI: the `second` path parameter was `required: false`, which OAS rejects
  ("For path parameter second the required value should be true"); every path
  parameter is now required.

### Verified

- Frontend overflow/console scan (pending since 4.1.0): `/`, `/docs` and
  `/v1/status` at 390 px and 1440 px — no horizontal overflow, zero console
  errors.


## [5.0.0] — 2026-12-05

### Breaking

- The orbit feed moved from `/v1/tle` to `/v1/soi`. `/v1/eoi` and `/v1/esoi`
  are equivalent aliases; all three are case-insensitive.
- The output format is a path segment, not `OIF`: `/v1/soi/omm`, `/csv`, `/json`,
  `/json-pretty`, `/kvn`, `/xml`, `/tle`. Bare `/v1/soi` returns OMM. A format
  and a source may share the path in either order.
- `/tle`, `/tle/{source}`, `/satnogs/*` and their `.php` shims are retired and
  answer `410 Gone` with `Link: </v1/soi>; rel="successor-version"`.

### Deprecated

- `/v1/tle` and `/v1/tle/{source}` keep serving until 2027-06-30 with
  `Deprecation: true` and `Sunset: Tue, 30 Jun 2027 00:00:00 GMT`.


## [4.1.1] — 2026-12-05

### Changed

- `openapi.yaml`: each AMSAT document is its own path (`/v1/amsat/catalog`,
  `/reports`, `/summary`, `/statuses`, `/health`, `/satellites`, `/sat-info`),
  all under the AMSAT tag, with only the parameters AMSAT documents for that
  document. The tag moves between Catalogue and Admin.
- `bin/warmup.sh` targets `tle,satellites,transmitters,amsat-api`; the dead
  `amsat-status` target (deleted dataset, 4.0.0) is gone. `refresh --target=amsat-api`
  warms the seven proxied documents through the same cache the request path reads.


## [4.1.0] — 2026-12-05

### Added

- `/v1/amsat/{document}` — a read-only proxy of AMSAT's own status API (v1.5),
  mapping `catalog`, `reports`, `summary`, `statuses`, `health`, `satellites` and
  `sat-info` to `https://status.amsat.org/api/v1/<document>.php`. The body is
  returned unchanged and cached for 300 s, which is AMSAT's own polling floor.
  `POST /reports.php` and the admin `gpdata-sync.php` are not exposed.
- `llms.txt` and `llms-full.txt` at the web root: a machine-readable index of the
  API and a one-file reference for language models.

### Changed

- AMSAT data is no longer re-derived: the previous turn removed the self-made
  endpoints, and this one restores a single pass-through so there is one answer
  to "what does AMSAT say".


## [3.6.0] — 2026-12-05

### Added

- TLS policy on the site vhost: TLS 1.2 and 1.3 only (1.1 and below retired),
  HTTP/3 over QUIC alongside HTTP/2 and HTTP/1.1, and the post-quantum hybrid
  X25519MLKEM768 with classical fallback.
- HSTS is sent for every non-API response (`max-age=31536000; includeSubDomains`);
  API responses do not send it, so the API stays reachable over plain HTTP.
- Non-API paths on plain HTTP redirect to HTTPS with 301.

### Changed

- Version numbers drop the `+ra` build suffix: `3.6.0` is the first release
  named in plain SemVer. Earlier tags keep their names.


## [3.5.0] — 2026-12-05

### Added

- **`OIF=csv` and `OIF=xml`**, plus `?pretty=true` for the JSON encodings. Between
  `tle`, `tlejson`, `json`, `omm`, `kvn`, `csv` and `xml` the same element set can
  now be had in every encoding AutoTLE publishes.
- **Alpha-5 catalogue numbers.** A NORAD id above 99999 is no longer dropped: it is
  encoded into TLE's five-character satellite-number field the standard way
  (`A0000` = 100000 … `Z9999` = 339999), and the original number stays in
  OMM/JSON/KVN/CSV/XML. `normalizeNorad()` accepts six digits and Alpha-5.
- **Multi-format upstream fetch for CelesTrak**: `JSON → KVN → CSV → XML → TLE`,
  the order AutoTLE uses. Each encoding is one attempt with a 20 s timeout; the
  first one that parses wins, and TLE remains the last resort.

### Changed

- `openapi.yaml` re-orchestrated: paths grouped by tag, a `problem+json` body on
  every failure a route can produce, `OifParam` documenting all seven encodings.
  28 paths / 30 operations / 55 schemas unchanged.


## [3.4.0] — 2026-12-05

### Added

- **`?OIF=` (Orbit Information Format)** on `/v1/tle` and `/v1/tle/{source}`:
  `tle` (default), `tlejson`, `json`, `omm`, `kvn`. One value at a time; several
  is a `400` rather than a guess.
- **`?raw=true`** on `/v1/satellites` and `/v1/transmitters`: the upstream
  document verbatim, no envelope, no pagination, no projection. What the old API
  did, back on request.
- **OMM ingestion.** CelesTrak is fetched as OMM when available (`FORMAT=omm`),
  with the TLE endpoint kept as the fallback. Records keep the raw OMM alongside
  their TLE lines, so an OMM client gets upstream precision rather than a value
  re-derived from fixed-width text.
- **Cache freshness alerts** in `/v1/health`: `alerts[]` gains `cache_stale`
  with the offending sources when a cache is older than `max(2×TTL, 24 h)`.
- GitHub Actions CI (syntax, tests, OpenAPI contract) and this changelog.

### Fixed

- ISO epoch → TLE epoch lost the sub-second fraction (about 0.5 s of drift).
- BSTAR and the other exponential TLE fields ignored the exponent's sign
  (`85947-4` was read as `8.6e+03` instead of `8.6e-05`).
- Two announcement tests were pinned to absolute dates and would fail forever
  after 2026-12-01.

### Changed

- `OIF=json` now means **OMM JSON**; the TLE envelope moved to `OIF=tlejson`.
  `OIF=omm` is kept as an alias of `json`.

## [3.3.1] — 2026-11-16

### Security

- The admin token is accepted from `X-Admin-Token` / `Authorization: Bearer`
  only; `?token=` is refused unless `admin.allow_query_token` is enabled (it
  lands in access logs, shell history and Referer headers).

### Fixed

- `.git` inside the web root is refused by one nginx rule and now asserted by a
  test; `.user.ini` and other per-server files are no longer tracked, so a
  `git pull` on the host cannot fail on an immutable file.

## [3.3.0] — 2026-11-14

### Added

- First public release: merged TLE and satellite metadata API, OpenAPI 3.1
  reference, RFC 9457 errors, edge caching with stale-while-revalidate, three
  languages in one document, seasonal themes, encrypted landing-page media,
  IndexNow and Bing submission, sitemap/JSON-LD search metadata.

### Changed

- Version moved from `3.2.12-RA` to `3.3.0+ra`. `-RA` reads as a *pre-release*
  of 3.2.12 to every SemVer tool; `+ra` is build metadata.

[Unreleased]: https://github.com/112012201/AzureOpenAPI-Satellite/compare/v3.6.0...HEAD
[3.6.0]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.6.0
[3.5.0]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.5.0
[3.4.0]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.4.0
[3.3.1]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.3.1
[3.3.0]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.3.0
