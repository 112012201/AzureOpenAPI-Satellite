# HAM Service Network 主机与节点迁移

日期：2026-12-25

状态：仓库、源站代码与 nginx vhost 已支持新主机名；下列 **DNS 记录** 与 **CDN 控制台配置** 由运维在控制台完成，截至本文日期尚未配置。

## 1. 目标拓扑

- `sat.hamservice.net`：新的主域名与 canonical 主机；保持 A 记录指向源站 `154.64.249.233`。
- 它同时是各 CDN 的统一回源 Host，**不要**把 `sat.hamservice.net` CNAME 到任何 CDN，否则会造成自回源。
- 四个节点先 CNAME 到原节点；待节点问题处理后，再把各别名改到新节点。
- 源站 nginx 的 `server_name` 与 `valid_referers` 已包含主域名和四个节点别名。
- 源站证书为 Let's Encrypt，SAN 已覆盖 `*.hamservice.net` 与 `hamservice.net`（2026-12-25 检查，2027-03-25 到期）。

## 2. DNS 记录

| 主机 | 类型 | 目标 | 角色 |
| --- | --- | --- | --- |
| `sat.hamservice.net` | A | `154.64.249.233` | 主域名；已存在，确认保持不变 |
| `sat-edge.hamservice.net` | CNAME | `satellite.api.authskin.xyz` | EdgeOne 节点；待添加 |
| `sat-tcdn.hamservice.net` | CNAME | `satellite.cdn.authskin.xyz` | 腾讯云标准 CDN 节点；待添加 |
| `sat-anycdn.hamservice.net` | CNAME | `satellite.db.authskin.xyz` | AnyCDN 节点；待添加 |
| `sat-source.hamservice.net` | CNAME | `satellite.authskin.xyz` | 源站节点；待添加 |

原 `satellite.api.authskin.xyz`、`satellite.cdn.authskin.xyz`、`satellite.db.authskin.xyz`、`satellite.authskin.xyz` 继续保留，不要删除。

## 3. CDN 回源 Host

在 EdgeOne、腾讯云 CDN 与 AnyCDN 三个控制台中，逐一把回源请求的 Host 头改为 `sat.hamservice.net`。同时把 `sat-edge.hamservice.net`、`sat-tcdn.hamservice.net`、`sat-anycdn.hamservice.net` 分别添加到对应 CDN 站点的加速域名列表并绑定证书；只加 CNAME 但未在 CDN 登记域名时，边缘不会按预期提供该主机名。

- 源站地址可以保持当前配置；不要把回源目标指向某个 CDN 主机名。
- 若控制台将“回源域名/Host 头”和“回源 SNI/证书校验域名”分开，两项都填 `sat.hamservice.net`。
- 改完后从各 CDN 节点请求 `/v1/health`，确认 200 且 `x-service-version` 为当前版本。

## 4. 统一 Host 后的已知变化

源站 PHP 目前通过请求 Host 判断节点。CDN 统一使用 `Host: sat.hamservice.net` 回源后，源站会把这些请求视为源站（origin），`meta.endpoint`、节点表与缓存头提示可能暂时显示为源站。这是本次迁移接受的过渡行为；后续如要恢复节点识别，需要各 CDN 额外发送固定请求头并修改代码。

## 5. 验证

```bash
dig +short sat.hamservice.net
dig +short CNAME sat-edge.hamservice.net
dig +short CNAME sat-tcdn.hamservice.net
dig +short CNAME sat-anycdn.hamservice.net
dig +short CNAME sat-source.hamservice.net

curl -fsS https://sat.hamservice.net/v1/health
curl -fsS https://sat-source.hamservice.net/v1/health
curl -fsS https://sat-edge.hamservice.net/v1/health
curl -fsS https://sat-tcdn.hamservice.net/v1/health
curl -fsS https://sat-anycdn.hamservice.net/v1/health
```

## 6. 回滚

删除四个 `sat-*` CNAME 即可停用节点别名；把各 CDN 的回源 Host 改回原节点域名即可恢复节点识别。`sat.hamservice.net` 的主机名与 canonical 配置不依赖上述改动的完成。
