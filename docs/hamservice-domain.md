# HAM Service Network 主机与节点迁移

日期：2026-12-25

状态：主域名已上线；源站 nginx 的 302 临时跳转已启用；`sat-edge`、`sat-tcdn`、`sat-anycdn` 的 A 记录已指向源站 `154.64.249.233`。公网 DNS 缓存仍在收敛。`sat-source` 当前通过既有源站域名解析，已可返回 302。

## 1. 当前拓扑

- `sat.hamservice.net`：主域名与 canonical 主机，A 记录指向源站 `154.64.249.233`；不跳转。
- `sat-edge.hamservice.net`、`sat-tcdn.hamservice.net`、`sat-anycdn.hamservice.net`：A 记录指向源站，由源站返回 302 到对应现有节点域名。
- `sat-source.hamservice.net`：CNAME 到 `satellite.authskin.xyz`，同样到达源站并获得 302。后续可改为 A 记录以统一形式，功能不变。
- 源站 nginx 的 `server_name` 与 `valid_referers` 已包含主域名和四个节点别名。
- 源站证书为 Let's Encrypt，SAN 已覆盖 `*.hamservice.net` 与 `hamservice.net`（2026-12-25 检查，2027-03-25 到期）。
- 既有 `satellite.api.authskin.xyz`、`satellite.cdn.authskin.xyz`、`satellite.db.authskin.xyz`、`satellite.authskin.xyz` 继续服务，不要删除。

## 2. DNS 当前记录

| 主机 | 当前记录 | 目标 |
| --- | --- | --- |
| `sat.hamservice.net` | A | `154.64.249.233`（主域名） |
| `sat-edge.hamservice.net` | A | `154.64.249.233` |
| `sat-tcdn.hamservice.net` | A | `154.64.249.233` |
| `sat-anycdn.hamservice.net` | A | `154.64.249.233` |
| `sat-source.hamservice.net` | CNAME | `satellite.authskin.xyz` |

权威 DNS 已核对为以上记录；部分公共递归解析器可能暂时缓存旧的 CNAME（TTL 内），等待缓存刷新即可。当前 302 临时方案下无需再改 DNS。

## 3. 源站 nginx 302

源站 vhost 中新增 `$satapi_node_redirect` map 和 server 级 302 跳转。规则位于 HTTP→HTTPS 跳转之前，保留路径与查询参数；`sat.hamservice.net` 不在 map 中。

| 请求主机 | 302 目标 |
| --- | --- |
| `sat-edge.hamservice.net` | `https://satellite.api.authskin.xyz` |
| `sat-tcdn.hamservice.net` | `https://satellite.cdn.authskin.xyz` |
| `sat-anycdn.hamservice.net` | `https://satellite.db.authskin.xyz` |
| `sat-source.hamservice.net` | `https://satellite.authskin.xyz` |

本次 nginx 配置为生产运行时配置，不在 Git 仓库；修改前备份在 `/tmp/satapi-vhost-before-302.conf`。

`lib/Config.php` 的 `endpoints.registry.*.target` 必须与上面的 302 目标保持一致：浏览器端节点探测与切换直接使用该 target，不再经过 302 跳转。修改 nginx 跳转时同步更新该配置。

## 4. 后续 CDN 直连（可选，暂时延后）

如后续恢复 CDN 节点直连，再分别把 `sat-edge`、`sat-tcdn`、`sat-anycdn` 加入 EdgeOne、腾讯云 CDN、AnyCDN 的加速域名并绑定证书，将回源 Host 与 SNI 设为 `sat.hamservice.net`，然后从 map 中移除对应主机。统一 Host 后，节点识别会退化为 origin，`meta.endpoint` 与缓存头提示需要另行处理。

## 5. 验证

```bash
dig +short sat.hamservice.net       # 154.64.249.233
dig +short sat-edge.hamservice.net  # 154.64.249.233
dig +short sat-tcdn.hamservice.net  # 154.64.249.233
dig +short sat-anycdn.hamservice.net # 154.64.249.233
dig +short sat-source.hamservice.net # CNAME satellite.authskin.xyz

curl -sSI https://sat-edge.hamservice.net/v1/health
curl -sSI https://sat-tcdn.hamservice.net/v1/health
curl -sSI https://sat-anycdn.hamservice.net/v1/health
curl -sSI https://sat-source.hamservice.net/v1/health
```

预期为 `302`，且 `Location` 指向对应现有节点域名；若个别递归解析器仍缓存旧记录，可能暂时失败。`sat.hamservice.net/v1/health` 预期为 `200`。

## 6. 回滚

在源站 vhost 中移除 `$satapi_node_redirect` 的 map 与 302 判断并重载 nginx，即可恢复直连源站；需要保留 302 跳转时无需修改 DNS。若完全回退到旧节点方案，再将三个新节点的 A 记录改回对应 CNAME。
