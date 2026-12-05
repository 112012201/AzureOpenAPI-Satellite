---
id: soi-prefix-2026-12
lang: zh-Hans
title: 主轨道接口迁移至 /v1/soi，旧地址终止服务公告
date: 2026-12-05
author: Announcement system
level: urgent
refusable: false
expires: 2027-06-30
---

## 一、事项

主轨道接口由 `/v1/tle` 迁移至 `/v1/soi`。`/v1/eoi`、`/v1/esoi` 为等价别名，三者大小写不敏感。

输出格式由查询参数改为路径段：`/v1/soi/omm`、`/v1/soi/csv`、`/v1/soi/json`、`/v1/soi/json-pretty`、`/v1/soi/kvn`、`/v1/soi/xml`、`/v1/soi/tle`。未指定格式时返回 OMM。

格式段与数据源段可同时出现且顺序不敏感，例如 `/v1/soi/omm/weather` 与 `/v1/soi/weather/xml`。

## 二、旧地址安排

1. `/v1/tle` 与 `/v1/tle/{source}` 继续可用至 2027-06-30，响应携带 `Deprecation: true` 与 `Sunset: Tue, 30 Jun 2027 00:00:00 GMT`。
2. `/tle`、`/tle/{source}`、`/satnogs/*` 及对应 `.php` 转发地址自本公告发布起终止服务，返回 `410 Gone`。

## 三、影响范围

3. 轮询 `/tle` 或 `/satnogs/*` 的客户端将收到 `410 Gone`，不再返回数据。
4. 仅使用 `/v1/tle*` 的客户端在 2027-06-30 前不受影响。

## 四、需要采取的行动

5. 将旧地址调用改为 `/v1/soi` 及其格式路径。
6. 检查客户端是否依赖 `OIF` 查询参数；该参数仍然有效，但新路径以路径段为准。

## 五、生效时间

迁移即刻生效；旧 `/v1/tle*` 于 2027-06-30 终止。

## 六、查询渠道

接口契约：https://satellite.api.authskin.xyz/openapi.yaml

服务状态：https://satellite.api.authskin.xyz/v1/status

联系渠道：【待补充】
