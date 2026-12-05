# Changelog

All notable changes to this project are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The suffix after `+` is build metadata (`3.4.0+ra` is release `3.4.0`); anything
after `-` would be a pre-release.

## [Unreleased]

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

[Unreleased]: https://github.com/112012201/AzureOpenAPI-Satellite/compare/v3.4.0...HEAD
[3.4.0]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.4.0
[3.3.1]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.3.1
[3.3.0]: https://github.com/112012201/AzureOpenAPI-Satellite/releases/tag/v3.3.0
