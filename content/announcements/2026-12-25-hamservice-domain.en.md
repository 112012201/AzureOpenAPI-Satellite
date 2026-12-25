---
id: hamservice-domain-2026-12-r2
lang: en
title: sat.hamservice.net primary hostname, HAM Service Network alias and temporary 302 node entry
date: 2026-12-25
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-06-30
---

## 1. Scope

`https://sat.hamservice.net` is now the service's primary hostname and canonical address. The main name remains **AzureOpenAPI for Satellite**, with the alias **HAM Service Network (Satellite)** (a.k.a.). Existing `*.authskin.xyz` addresses continue to serve the same service.

This announcement replaces the earlier primary-hostname and brand-alias announcement published today; this version is authoritative.

## 2. Node entry and temporary redirects

The four `sat-*` node entry points are connected to the origin. `sat-edge`, `sat-tcdn` and `sat-anycdn` use A records to the origin `154.64.249.233`; `sat-source` uses the existing origin hostname. The origin returns a **302 temporary redirect** to the corresponding existing node hostnames:

- `sat-edge.hamservice.net` → `https://satellite.api.authskin.xyz`
- `sat-tcdn.hamservice.net` → `https://satellite.cdn.authskin.xyz`
- `sat-anycdn.hamservice.net` → `https://satellite.db.authskin.xyz`
- `sat-source.hamservice.net` → `https://satellite.authskin.xyz`

The primary hostname `sat.hamservice.net` is not redirected and continues to serve the site and API directly.

## 3. Current status

- Active: primary hostname, canonical URLs, OpenAPI, the brand alias in the site and docs, and the origin 302 temporary redirects for all four nodes.
- The A records for `sat-edge`, `sat-tcdn` and `sat-anycdn` are switched. While DNS caches refresh, individual recursive resolvers may briefly retain old records. If you hit a certificate or resolution error, retry later or use `sat.hamservice.net` / an existing `*.authskin.xyz` address.
- Direct CDN acceleration and the unified origin Host change are deferred and will be described separately.

## 4. Required actions

No client changes are required. If node resolution still hits an old DNS cache, retry later or continue using the primary hostname or an existing node address.

## 5. References

Service status: https://sat.hamservice.net/v1/status

API contract: https://sat.hamservice.net/openapi.yaml

## 6. Effective date

2026-12-25; the 302 temporary redirects for all four node entries are active. Full DNS cache refresh may take some time.
