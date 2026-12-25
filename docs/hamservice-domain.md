# HAM Service Network 主机与节点迁移

日期：2026-12-25

状态：主域名已上线；源站 nginx 已配置四个节点的 302 临时跳转。下列 DNS 切换（CNAME → A）仍需在 DNS 控制台完成。

## 1. 当前拓扑

- `sat.hamservice.net`：主域名与 canonical 主机，A 记录指向源站 `154.64.249.233`。主域名不跳转。
- 四个 `sat-*` 节点将使用 A 记录指向源站；源站返回 302 临时重定向到对应现有节点域名。
- 源站 nginx 的 `server_name` 与 `valid_referers` 已包含主域名和四个节点别名。
- 源站证书为 Let's Encrypt，SAN 已覆盖 `*.hamservice.net` 与 `hamservice.net`（2026-12-25 检查，2027-03-25 到期）。
- 既有 `satellite.api.authskin.xyz`、`satellite.cdn.authskin.xyz`、`satellite.db.authskin.xyz`、`satellite.authskin.xyz` 继续服务，不要删除。

## 2. DNS 切换（DNS 控制台待办）

删除下列四个 CNAME 记录，改为 A 记录 `154.64.249.233`：

| 主机 | 当前解析（待替换） | 目标 |
| --- | --- | --- |
| `sat-edge.hamservice.net` | CNAME `satellite.api.authskin.xyz` | A `154.64.249.233` |
| `sat-tcdn.hamservice.net` | CNAME `satellite.cdn.authskin.xyz` | A `154.64.249.233` |
| `sat-anycdn.hamservice.net` | CNAME `satellite.db.authskin.xyz` | A `154.64.249.233` |
| `sat-source.hamservice.net` | CNAME `satellite.authskin.xyz` | A `154.64.249.233` |

`sat-source` 目前已经通过 CNAME 到达源站并返回 302；切换到 A 不是功能前提，但为保持四个节点一致仍列入清单。

切换前，`sat-edge`、`sat-tcdn`、`sat-anycdn` 仍先经过现有 CDN 节点，HTTPS 会失败；切换并等待缓存过期后，四个节点均由源站返回 302。

## 3. 源站 nginx 302

源站 vhost 中新增 `$satapi_node_redirect` map 和 server 级 302 跳转。规则位于 HTTP→HTTPS 跳转之前，保留路径与查询参数；`sat.hamservice.net` 不在 map 中。

| 请求主机 | 302 目标 |
| --- | --- |
| `sat-edge.hamservice.net` | `https://satellite.api.authskin.xyz` |
| `sat-tcdn.hamservice.net` | `https://satellite.cdn.authskin.xyz` |
| `sat-anycdn.hamservice.net` | `https://satellite.db.authskin.xyz` |
| `sat-source.hamservice.net` | `https://satellite.authskin.xyz` |

本次 nginx 配置为生产运行时配置，不在 Git 仓库；修改前备份在 `/tmp/satapi-vhost-before-302.conf`。

## 4. 后续 CDN 直连（可选，暂时延后）

如后续恢复 CDN 节点直连，再分别把 `sat-edge`、`sat-tcdn`、`sat-anycdn` 加入 EdgeOne、腾讯云 CDN、AnyCDN 的加速域名并绑定证书，将回源 Host 与 SNI 设为 `sat.hamservice.net`，然后从 map 中移除对应主机。统一 Host 后，节点识别会退化为 origin，`meta.endpoint` 与缓存头提示需要另行处理。

## 5. 验证

DNS 切换后：

```bash
dig +short sat-edge.hamservice.net    # 应为 154.64.249.233
dig +short sat-tcdn.hamservice.net    # 应为 154.64.249.233
dig +short sat-anycdn.hamservice.net  # 应为 154.64.249.233
dig +short sat-source.hamservice.net  # 应为 154.64.249.233

curl -sSI https://sat-edge.hamservice.net/v1/health
curl -sSI https://sat-tcdn.hamservice.net/v1/health
curl -sSI https://sat-anycdn.hamservice.net/v1/health
curl -sSI https://sat-source.hamservice.net/v1/health
```

预期为 `302`，且 `Location` 指向对应现有节点域名。`sat.hamservice.net/v1/health` 预期为 `200`。

## 6. 回滚

在源站 vhost 中移除 `$satapi_node_redirect` 的 map 与 302 判断并重载 nginx，即可恢复直连源站；需要保留 302 跳转时无需修改 DNS。若完全回退到旧 CNAME 方案，再将四个 A 记录改回对应 CNAME。
