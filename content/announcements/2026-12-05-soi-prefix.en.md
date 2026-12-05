---
id: soi-prefix-2026-12
lang: en
title: Orbit API moves to /v1/soi; legacy addresses retired
date: 2026-12-05
author: Announcement system
level: urgent
refusable: false
expires: 2027-06-30
---

## 1. Change

The orbit API moves from `/v1/tle` to `/v1/soi`. `/v1/eoi` and `/v1/esoi` are equivalent aliases. All three are case-insensitive.

The output format is now a path segment instead of a query parameter: `/v1/soi/omm`, `/v1/soi/csv`, `/v1/soi/json`, `/v1/soi/json-pretty`, `/v1/soi/kvn`, `/v1/soi/xml`, `/v1/soi/tle`. Without a format, OMM is returned.

A format segment and a source segment may appear together, in either order: `/v1/soi/omm/weather` and `/v1/soi/weather/xml` are both valid.

## 2. Legacy addresses

1. `/v1/tle` and `/v1/tle/{source}` keep working until 30 June 2027 and carry `Deprecation: true` and `Sunset: Tue, 30 Jun 2027 00:00:00 GMT`.
2. `/tle`, `/tle/{source}`, `/satnogs/*` and their `.php` shims stop serving as of this notice and return `410 Gone`.

## 3. Impact

3. Clients polling `/tle` or `/satnogs/*` receive `410 Gone` and no data.
4. Clients using only `/v1/tle*` are unaffected until 30 June 2027.

## 4. Required actions

5. Replace legacy calls with `/v1/soi` and its format paths.
6. Check whether the client still sends `OIF`; the parameter remains valid, but the new paths take precedence.

## 5. Effective date

The migration is effective immediately; `/v1/tle*` is retired on 30 June 2027.

## 6. References

API contract: https://satellite.api.authskin.xyz/openapi.yaml

Service status: https://satellite.api.authskin.xyz/v1/status

Contact: [to be supplied]
