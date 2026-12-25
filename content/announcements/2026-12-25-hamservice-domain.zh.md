---
id: hamservice-domain-2026-12-r2
lang: zh-Hans
title: sat.hamservice.net 主域名上线、HAM Service Network 别名与节点临时 302 接入
date: 2026-12-25
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-06-30
---

## 一、事项

`https://sat.hamservice.net` 现为服务主域名与 canonical 地址；主名称仍为 **AzureOpenAPI for Satellite**，a.k.a. **HAM Service Network (Satellite)**。既有 `*.authskin.xyz` 地址继续提供相同服务。

本公告替代今日较早发布的主域名与品牌别名公告，内容以本版为准。

## 二、节点入口与临时跳转

四个 `sat-*` 节点入口已接入源站；其中 `sat-edge`、`sat-tcdn`、`sat-anycdn` 使用 A 记录直连源站 `154.64.249.233`，`sat-source` 使用既有源站域名解析。访问任一节点地址时，源站返回 **302 临时重定向**到对应的现有节点域名：

- `sat-edge.hamservice.net` → `https://satellite.api.authskin.xyz`
- `sat-tcdn.hamservice.net` → `https://satellite.cdn.authskin.xyz`
- `sat-anycdn.hamservice.net` → `https://satellite.db.authskin.xyz`
- `sat-source.hamservice.net` → `https://satellite.authskin.xyz`

主域名 `sat.hamservice.net` 不做跳转，继续直接提供站点与 API。

## 三、当前状态

- 已生效：主域名、canonical、OpenAPI、站点与文档中的品牌别名；四个节点的源站 302 临时跳转。
- `sat-edge`、`sat-tcdn`、`sat-anycdn` 的 A 记录已切换；DNS 缓存刷新期间，个别递归解析器可能短暂保留旧记录。如遇证书或解析异常，请稍后重试，或使用 `sat.hamservice.net` / 既有 `*.authskin.xyz` 地址。
- CDN 加速域名与统一回源 Host 的直接接入暂时延后，后续另行说明。

## 四、需要采取的行动

无需修改现有客户端。如节点解析仍命中旧 DNS 缓存，请稍后重试；也可继续使用主域名或既有节点地址。

## 五、查询渠道

服务状态：https://sat.hamservice.net/v1/status

接口契约：https://sat.hamservice.net/openapi.yaml

## 六、生效时间

2026-12-25；四个节点入口的 302 临时跳转已生效；DNS 缓存完全刷新可能需要一些时间。
