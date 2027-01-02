# HAM Service Network

> 业余无线电 · 卫星 · 开源协作

HAM Service Network 是一个面向业余无线电与卫星爱好者的开源协作组织，专注公开数据接口、实用工具与社区协作。

## 项目

### [AzureOpenAPI-Satellite](https://github.com/hamservice/AzureOpenAPI-Satellite) — HAM Service Network (Satellite)

一个只读、缓存友好的开源卫星 API，服务公开卫星目录与业余无线电社区：

- 合并 CelesTrak、AMSAT、SatNOGS 的轨道数据，默认 CCSDS OMM，也提供 TLE / CSV / XML / KVN 等格式
- 卫星目录、转发器目录、AMSAT 状态转发与健康检查
- 多节点直连（EdgeOne / AnyCDN / 腾讯云 CDN / 源站）；浏览器测速后直接访问最快节点，不经 302
- 人机验证、维护开关、缓存状态与公开 OpenAPI 3.1 契约

在线试用：<https://sat.hamservice.net> · 文档：<https://sat.hamservice.net/docs> · 服务状态：<https://sat.hamservice.net/v1/status>

许可证：GPL-3.0（上游数据归各来源所有）。

### [HAM_AwesomeSoftware](https://github.com/hamservice/HAM_AwesomeSoftware)

帮助业余无线电爱好者筛选好用、免费或无广告、开源（含半开源）的软件，降低软件筛选与试用成本。

## 参与协作

欢迎协调修改、提交 Issue 与 Pull Request，也欢迎补充数据源、节点、文档和改进建议。

- 每个改动通过 Pull Request 提交，并通过 `test` 与 `WorkerFlow Security` 检查
- 许可证与历史公告保持原样，不覆盖他人的历史记录
- 报告问题：<https://github.com/hamservice/AzureOpenAPI-Satellite/issues>

## 联系

- 网站：<https://sat.hamservice.net>
- GitHub：<https://github.com/hamservice>

## 许可证

本项目代码以 **GPL-3.0** 发布；轨道数据与目录记录归 CelesTrak、AMSAT、SatNOGS 等项目所有，按上游条款使用与署名。
