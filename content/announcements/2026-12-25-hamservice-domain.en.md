---
id: hamservice-domain-2026-12
lang: en
title: sat.hamservice.net primary hostname and HAM Service Network brand alias
date: 2026-12-25
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-06-30
---

## 1. Scope

The service now has a primary hostname, `https://sat.hamservice.net`. The main name remains **AzureOpenAPI for Satellite**, with the added alias **HAM Service Network (Satellite)** (a.k.a.). All existing `authskin.xyz` addresses remain available.

## 2. Changes

1. The site canonical URL, Open Graph metadata, sitemap, robots and WebSocket URL now use `sat.hamservice.net`.
2. The host registry and node table use four new node entry points: `sat-edge.hamservice.net` (EdgeOne), `sat-tcdn.hamservice.net` (Tencent Cloud standard CDN), `sat-anycdn.hamservice.net` (AnyCDN), and `sat-source.hamservice.net` (origin). The old node hostnames remain as aliases.
3. The OpenAPI 3.1 `servers` list now contains the primary hostname and four nodes, including the Tencent Cloud standard CDN node; `info.title` and SEO structured data show the a.k.a. The API `meta.service` value remains `AzureOpenAPI for Satellite`.
4. The previous `satellite.api.authskin.xyz`, `satellite.cdn.authskin.xyz`, `satellite.db.authskin.xyz` and `satellite.authskin.xyz` addresses continue to serve the same service.

## 3. Current status

- Active: primary hostname, canonical URLs, OpenAPI, the a.k.a. display, and this notice.
- Pending: DNS records for the four `sat-*` node hostnames have not been added. They will first CNAME to the corresponding original node hostnames and become reachable after DNS takes effect.
- Pending: each CDN node will use `Host: sat.hamservice.net` for origin requests. Until that switch is complete, origin requests continue as before; after the switch the origin will temporarily be unable to distinguish the CDNs by Host, so node labels and cache-header hints may temporarily show the origin. `sat.hamservice.net` currently resolves directly to the origin.

## 4. Required actions

5. No client changes are required. Until the node-alias DNS records are live, continue using `sat.hamservice.net` or an existing address.
6. To use a particular CDN node, wait for its `sat-*` hostname to resolve before changing the base URL.

## 5. References

Service status: https://sat.hamservice.net/v1/status

API contract: https://sat.hamservice.net/openapi.yaml

## 6. Effective date

2026-12-25; node aliases and the CDN origin Host switch take effect when their DNS and CDN console configuration is completed.
