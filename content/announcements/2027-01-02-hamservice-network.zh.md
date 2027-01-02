---
id: hamservice-network-2027-01
lang: zh-Hans
title: 站点更名与节点直连公告：HAM Service Network (Satellite)
date: 2027-01-02
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-07-01
---

## 一、事项

站点正式更名为 **HAM Service Network (Satellite)**，Logo 不变。原 `AzureOpenAPI for Satellite` 名称退役；接口、路径与数据格式保持不变。

## 二、域名与节点迁移

- 主域名与规范地址保持 `https://sat.hamservice.net`。
- 四个节点入口 `sat-edge.hamservice.net`、`sat-anycdn.hamservice.net`、`sat-tcdn.hamservice.net`、`sat-source.hamservice.net` 分别解析到 EdgeOne、AnyCDN、腾讯云 CDN 与源站节点；**不再有 302 跳转**，各节点直接提供站点与接口。
- 原 `*.authskin.xyz` 域名全部改为 A 记录；`satellite.authskin.xyz`、`satellite.api.authskin.xyz`、`satellite.cdn.authskin.xyz`、`satellite.db.authskin.xyz` 继续服务并使用同一自动选路。
- 打开页面后浏览器会测量各节点延迟，并把只读 API 请求直接发往最快节点（无 301/302）；源站不做 API 反向代理。响应头 `X-Routing-for` 标明实际应答的节点。同意、管理、维护等状态端点仍由当前源站处理。

## 三、修复

- Service Worker：维护时的 503 状态码不再被加载页掩盖为 200。
- Cap 人机验证：校验地址修正为 `https://sat.hamservice.net/cap/siteverify`，`*.hamservice.net` 不再失败。
- `/media-key`：会话 Cookie 在 `*.hamservice.net` / `*.authskin.xyz` 内共享，旧同名 Cookie 不再导致部分情况 403。
- API 代码许可证由 MIT 变更为 GPLv3（GPL-3.0）；上游数据仍归各来源所有。

## 四、需要你做什么

无需修改客户端或 API 调用；DNS 缓存 TTL 内可能出现新旧记录并存，等待自然过期即可。仍然建议使用 `https://sat.hamservice.net`。

欢迎在 GitHub 协调修改与提交 Pull Request：https://github.com/hamservice/AzureOpenAPI-Satellite

## 五、查询渠道

服务状态：https://sat.hamservice.net/v1/status

接口契约：https://sat.hamservice.net/openapi.yaml

## 六、生效时间

2027-01-02。
