---
# ---------------------------------------------------------------------------
# 参考模板（不对外显示）。
#
# 本文件 `draft: true`，编译时被跳过，永远不会出现在公告板里，也不会被谁读到；
# 它的作用只是让下一个人照着写，而不是从零猜格式。
#
# 发布一条公告的完整流程：
#   1. 复制本文件：cp _template.md 2026-12-05-release-x-y-z.zh.md
#   2. 改 id / title / date / lang / level / expires，删掉 `draft: true` 这一行；
#   3. 需要英文版就再复制一份，**id 必须与中文版完全相同**、lang 写 en——
#      id 是「访客已读」记录的键，两种语言共用同一个 id；
#   4. 在服务器上跑 `php index.php announcements`，再访问站点确认。
#
# 字段说明：
#   id         1-64 字符 [a-z0-9-]，同一公告的多语言版本共用同一个 id（唯一硬约束）
#   lang       zh-Hans | zh-Hant | en | all（缺省 all = 对所有语言显示）
#   title      必填，一行，读者只看标题就知道发生了什么
#   date       必填，YYYY-MM-DD；带日期的公告在当天 00:00 起发布，未来日期=预约发布
#   author     缺省取站点配置
#   level      urgent | important | normal | minor（也接受 紧急/重要/一般/次要）
#   refusable  true 时出现「拒绝」，拒绝后正文被遮住（只有需要访客同意的公告才用）
#   ack        agree | read，缺省由 refusable 推出
#   expires    可选，含当天 23:59:59；到期自动下线，不必再动服务器
#   draft      true = 不编译（本文件就是靠它隐藏的）
# ---------------------------------------------------------------------------
id: template-example
lang: all
title: （模板）一句话说清这次变更的性质
date: 2026-12-05
author: Announcement system
level: normal
refusable: false
ack: read
expires: 2027-03-05
draft: true
---

## 一、事项

一句话说明变更本身：什么、从什么变成什么、影响谁。只写已经发生的事实，不写计划。

## 二、具体变更

1. 一条只讲一件事，读者能拿去核对的写数字（状态码、响应头、字段名、路径、时间）。
2. 编号全文连续，不按小节重新从 1 开始。
3. 写客户端能观察到的事实，不写内部实现；内部改动除非改变对外行为，否则不进公告。

## 三、影响范围

4. 谁受影响、以什么形式受影响。
5. 不受影响的部分也写明，这一条通常比受影响的部分更能减少提问。

## 四、需要采取的行动

6. 需要做什么；确实不需要就写「无需操作」，不要留空。

## 五、生效时间

YYYY-MM-DD。

## 六、查询渠道

服务状态：https://satellite.api.authskin.xyz/v1/status

接口契约：https://satellite.api.authskin.xyz/openapi.yaml

联系渠道：【待补充】
