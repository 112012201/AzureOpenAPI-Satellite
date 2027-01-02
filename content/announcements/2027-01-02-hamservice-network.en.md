---
id: hamservice-network-2027-01
lang: en
title: Site rename and direct-node routing — HAM Service Network (Satellite)
date: 2027-01-02
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-07-01
---

## 1. Scope

The site is now formally named **HAM Service Network (Satellite)**; the logo is unchanged. The former name `AzureOpenAPI for Satellite` is retired. Endpoints, paths and data formats are unchanged.

## 2. Domain and node migration

- The primary and canonical address stays `https://sat.hamservice.net`.
- The four node entries `sat-edge.hamservice.net`, `sat-anycdn.hamservice.net`, `sat-tcdn.hamservice.net` and `sat-source.hamservice.net` resolve to EdgeOne, AnyCDN, Tencent Cloud CDN and the origin node respectively. **There is no 302 redirect any more**; each node serves the site and API directly.
- All former `*.authskin.xyz` hostnames are now A records. `satellite.authskin.xyz`, `satellite.api.authskin.xyz`, `satellite.cdn.authskin.xyz` and `satellite.db.authskin.xyz` keep serving with the same automatic routing.
- Once a page is open, the browser measures each node and sends read-only API requests straight to the fastest node, with no 301/302. The server also probes the CDN nodes on a schedule: API requests arriving at `sat.hamservice.net` and the old authskin entry points are reverse-proxied directly to the fastest node, with no 301/302; a node host serves them itself. The `X-Routing-for` response header names the node that answered. Consent, admin and maintenance endpoints stay on the current origin.

## 3. Fixes

- Service Worker: a 503 maintenance status is no longer masked as 200 by the loading page.
- Cap verification: the verify URL is now `https://sat.hamservice.net/cap/siteverify`; verification no longer fails on `*.hamservice.net`.
- `/media-key`: the session cookie is shared across `*.hamservice.net` / `*.authskin.xyz`, and an old same-name cookie no longer causes intermittent 403 responses.

## 4. What you need to do

Nothing: clients and API calls need no change. Old and new DNS records may coexist until the TTL expires. `https://sat.hamservice.net` remains the recommended address.

## 5. References

Service status: https://sat.hamservice.net/v1/status

API contract: https://sat.hamservice.net/openapi.yaml

## 6. Effective date

2027-01-02.
