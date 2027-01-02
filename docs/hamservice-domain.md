# HAM Service Network 主机与节点迁移

日期：2027-01-02（2026-12-25 的 302 临时方案已退役）

状态：主域名与四个节点均直接提供站点；源站 nginx 的 `$satapi_node_redirect` 与 302 已移除。`sat-edge`、`sat-tcdn`、`sat-anycdn` 分别 CNAME 到 EdgeOne、腾讯云 CDN、AnyCDN；`sat-source` 指向源站；`sat.hamservice.net` 与所有 `*.authskin.xyz` 为源站 A 记录。

## 1. 当前拓扑

- 主域名与 canonical 主机：`sat.hamservice.net`（A → `154.64.249.233`，源站直接提供页面与接口）。
- CDN 节点入口（无 302）：`sat-edge.hamservice.net`（EdgeOne）、`sat-tcdn.hamservice.net`（腾讯云 CDN）、`sat-anycdn.hamservice.net`（AnyCDN）。
- 源站节点：`sat-source.hamservice.net`（CNAME → `satellite.authskin.xyz` → A `154.64.249.233`）。
- 旧 authskin 域名全部为 A 记录 → `154.64.249.233`：`satellite.authskin.xyz`、`satellite.api.authskin.xyz`、`satellite.cdn.authskin.xyz`、`satellite.db.authskin.xyz`、`1.bi3cff.authskin.xyz`。
- 源站 nginx 的 `server_name` 与 `valid_referers` 已包含主域名、四个节点与旧 authskin 主机。

## 2. DNS 当前记录

| 主机 | 记录 | 目标 |
| --- | --- | --- |
| `sat.hamservice.net` | A | `154.64.249.233` |
| `sat-edge.hamservice.net` | CNAME | `3zccnd8s8hj0.eo.dnse1.com`（EdgeOne） |
| `sat-tcdn.hamservice.net` | CNAME | `sat-tcdn.hamservice.net.cdn.dnsv1.com`（腾讯云 CDN） |
| `sat-anycdn.hamservice.net` | CNAME | `j2hab222.cnmnmsl.top`（AnyCDN） |
| `sat-source.hamservice.net` | CNAME | `satellite.authskin.xyz` |
| `satellite.authskin.xyz` 等旧 authskin 主机 | A | `154.64.249.233` |

## 3. 无跳转路由

源站 vhost 已删除 `$satapi_node_redirect` map 与 server 级 302 判断（备份 `/tmp/satapi-vhost-before-302.conf` 保留）。每个节点主机直接由对应 CDN 或源站提供站点，Host 保留为节点主机名。

- 服务端：`php index.php route` 定时（cron 每 2 分钟）探测三个 CDN 节点的 `/v1/health` 并写出 `data/state/route-best.txt`。源站 nginx 的 Lua 逻辑在路由器主机（`sat.hamservice.net` 与旧 authskin 主机）收到只读 API 路径（`/v1`、`/tle`、`/satnogs`、`/amsat`、`/health`、`/status`，排除 `v1/consent`、`v1/admin`、`v1/maintenance`、`v1/sw`）时直接 `proxy_pass` 到最快节点（Host 改为节点主机名，**无 301/302**）；节点主机（`sat-edge`/`sat-tcdn`/`sat-anycdn`/`sat-source`）不参与路由，避免 CDN 回源成环。状态文件过期或没有健康节点时回落到本地 PHP。
- 浏览器端 `assets/nodes.js` 也从访客网络探测各节点的 `/v1/health`，在非节点入口把最快的 CDN 节点作为只读 API 路由：同源 `GET/HEAD` 请求直接改发到节点（`mode: cors`、`credentials: omit`），**不经过 301/302**。`consent`、管理、维护与 ServiceWorker 仍由当前源站处理。
- 选定节点写入 `localStorage['satapi-route']`（10 分钟），`assets/sw.js` 的 API 加载页复用同一路由；节点入口自身不再二次路由。
- API 响应由 `lib/Http/Response.php` 输出 `X-Routing-for: <实际响应主机>`；`cors.expose_headers` 已包含该头。
- `endpoints.registry.*.target` 已删除：节点主机就是自己的目标，不再有 302 映射需要同步。

## 4. Cap 校验与会话 Cookie

- `Pow::verifyUrl()` 优先 `pow.verify_url`，否则 `seo.site` + `/cap/siteverify`（`https://sat.hamservice.net/cap/siteverify`）。旧 `www.authskin.xyz/cap/siteverify` 实测为 404，是 Cap 校验失败的根因。
- Cap 容器 `key:<siteKey>` 的 `corsOrigins` 已加入 `sat.hamservice.net`、四个节点与旧 authskin 主机。
- `cap_session` Cookie 在 `*.hamservice.net` / `*.authskin.xyz` 上带 `Domain`，同族节点共享；`Pow::hasValidSession()` 遍历全部同名 Cookie，旧 host-only 会话不再遮蔽有效值（修复 `/media-key` 部分 403）。

## 5. 验证

```bash
dig +short sat-edge.hamservice.net   # EdgeOne CNAME
curl -sSI https://sat-edge.hamservice.net/v1/health    # 200，X-Routing-for: sat-edge.hamservice.net
curl -sSI https://sat.hamservice.net/v1/health         # 200，X-Routing-for: 最快节点主机名（服务端反代）
```

（浏览器）访问 `https://sat.hamservice.net/`：`/v1/soi` 等只读 API 请求直接发往最快节点，无 3xx；响应头 `X-Routing-for` 标明节点。

## 6. 回滚

如需恢复旧拓扑：把三个节点的 DNS 改回 A 记录指向源站，并在 vhost 中恢复 `$satapi_node_redirect` map 与 302 判断（历史备份 `/tmp/satapi-vhost-before-302.conf`）。当前设计为无跳转直连，不建议回滚。
