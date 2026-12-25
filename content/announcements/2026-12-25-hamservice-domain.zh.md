---
id: hamservice-domain-2026-12
lang: zh-Hans
title: sat.hamservice.net 主域名上线与 HAM Service Network 品牌别名
date: 2026-12-25
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-06-30
---

## 一、事项

服务已启用主域名 `https://sat.hamservice.net`。主名称仍为 **AzureOpenAPI for Satellite**，并新增别名 **HAM Service Network (Satellite)**（a.k.a.）。原有 `authskin.xyz` 地址继续可用。

## 二、具体变更

1. 站点 canonical、Open Graph、sitemap、robots 与 WebSocket 地址已切换到 `sat.hamservice.net`。
2. 站点主机注册表与节点表改用四个新节点入口：`sat-edge.hamservice.net`（EdgeOne）、`sat-tcdn.hamservice.net`（腾讯云标准 CDN）、`sat-anycdn.hamservice.net`（AnyCDN）、`sat-source.hamservice.net`（源站）。旧节点域名保留为别名。
3. OpenAPI 3.1 的 `servers` 现包含主域名与四个节点，并新增腾讯云标准 CDN 节点；`info.title` 与 SEO 结构化数据也显示 a.k.a.。API 响应中的 `meta.service` 仍为 `AzureOpenAPI for Satellite`。
4. 旧地址 `satellite.api.authskin.xyz`、`satellite.cdn.authskin.xyz`、`satellite.db.authskin.xyz`、`satellite.authskin.xyz` 继续提供相同服务。

## 三、当前状态

- 已生效：主域名、canonical、OpenAPI、a.k.a. 展示与本站公告。
- 待生效：四个 `sat-*` 节点域名的 DNS 记录尚未添加。它们将先 CNAME 到各自的原节点域名，DNS 生效后才可访问。
- 待生效：各 CDN 节点将统一使用 `Host: sat.hamservice.net` 回源。切换完成前仍按当前方式回源；切换后源站会暂时无法通过 Host 区分各 CDN，节点标识与缓存头提示可能暂时显示为源站。`sat.hamservice.net` 当前直接解析到源站。

## 四、需要采取的行动

5. 无需修改现有客户端；在节点别名 DNS 生效前，请继续使用 `sat.hamservice.net` 或原有地址。
6. 如需使用特定 CDN 节点，请等待对应 `sat-*` 地址解析生效后再切换 Base URL。

## 五、查询渠道

服务状态：https://sat.hamservice.net/v1/status

接口契约：https://sat.hamservice.net/openapi.yaml

## 六、生效时间

2026-12-25；节点别名与 CDN 回源 Host 的切换时间以 DNS 与 CDN 控制台配置完成为准。
