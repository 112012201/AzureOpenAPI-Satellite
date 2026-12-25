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

为在 CDN 加速域名和证书切换完成前恢复节点入口，四个 `sat-*` 节点将使用 A 记录指向源站 `154.64.249.233`，由源站返回 **302 临时重定向**到对应的现有节点域名：

- `sat-edge.hamservice.net` → `https://satellite.api.authskin.xyz`
- `sat-tcdn.hamservice.net` → `https://satellite.cdn.authskin.xyz`
- `sat-anycdn.hamservice.net` → `https://satellite.db.authskin.xyz`
- `sat-source.hamservice.net` → `https://satellite.authskin.xyz`

主域名 `sat.hamservice.net` 不做跳转，继续直接提供站点与 API。

## 三、当前状态

- 已生效：主域名、canonical、OpenAPI、站点与文档中的品牌别名；`sat-source.hamservice.net` 当前已可经源站返回 302。
- 待生效（截至本公告发布时）：四个 `sat-*` 节点的 DNS A 记录切换尚未全部完成。`sat-edge`、`sat-tcdn`、`sat-anycdn` 当前仍经现有 CDN 节点解析，HTTPS 证书校验可能失败；切换前请使用 `sat.hamservice.net` 或既有 `*.authskin.xyz` 地址。
- CDN 加速域名与统一回源 Host 的直接接入暂时延后，后续另行说明。

## 四、需要采取的行动

无需修改现有客户端。在节点别名完成切换前，请继续使用主域名或现有节点地址。

## 五、查询渠道

服务状态：https://sat.hamservice.net/v1/status

接口契约：https://sat.hamservice.net/openapi.yaml

## 六、生效时间

2026-12-25；节点别名将在各自 A 记录与缓存更新完成后生效。
