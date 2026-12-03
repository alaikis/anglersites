# 提案：机器流量观测（bot 判定只用于统计剔除）

## 背景

老板要求："需要可判定（访客是不是机器人/爬虫），但是不用于内容应付，而是优化分析和流量剔除。"

现状：`Context::botClass()` 只用 UA 正则粗分成 `human / search_bot / other_bot`，且 `is_bot` 挂在条件字段白名单里。这有两层问题：

1. 判定太弱：UA 可随意伪造，没有反向 DNS 自证，也没有行为信号，看不起"假装真人"的爬虫；
2. 位置不对：`is_bot` 在条件白名单里，意味着可以按机器身份切换内容——这是 cloaking 的能力面，属于必须堵掉的红线。

## 目标

- 判定能力升级到"可用于统计与排查"的可信度：UA 声明 → 反向 DNS/官方网段自证 → 行为信号，三层叠加；
- 判定结果只落 `response_events`，后台与 CLI 可查，报表可剔流；
- 条件系统**硬拒绝**这批字段，不只是"恰好不在白名单"；
- 不提供 `is_reviewer / is_auditor`，不提供任何按机器身份切换内容的路径。

## 非目标

- 不识别广告平台审核员（技术上不可靠，且是规避行为的前置）；
- 不做内容应付/审核规避；
- 不改 `ResponsePool::resolve()` 的内容选择逻辑、不动 `dfid` 粘性、seed、policy 等既有分流机制；
- 不回填历史数据。

## 范围

| 变更 | 文件 |
| --- | --- |
| 判定引擎 | 新增 `app/Bot.php` |
| 上下文接入 | `app/Context.php`（`botClass()` 委托 `Bot::detect()`，新增 `Context::bot()`，`FIELDS` 移除 `is_bot`） |
| 条件隔离 | `app/Conditions.php`（新增 `MACHINE_FIELDS` 与显式拒绝） |
| 事件落库 | `migrations/008_bot_observation.sql`、`app/ResponsePool.php`（`recordEvent` / `recentEvents` / `botStats`） |
| 后台 | `app/Controllers/Admin.php`、`views/pages/responses.php`（流量构成卡片 + 流水流量列） |
| CLI | `bin/response.php`（`bot:stats` / `bot:check` / `log --human`）、`bin/variant.php`（移除 `is_bot` 上下文） |
| 测试 | 新增 `tests/bot_test.php`，`tests/admin_test.php` 增 2 条面板断言，`scripts/verify.sh` 纳入 |
| 文档 | `docs/design/…conditional-content-and-streaming-ssr.md` 修订、`docs/handover/2026-12-03-bot-traffic-observation.md` |

## 风险与对策

| 风险 | 对策 |
| --- | --- |
| 反向 DNS 拖慢请求 | 结果按 UA+IP 做静态缓存，一次请求只判一次；`BOT_RDNS=0` 可关 |
| 老库未迁移导致事件写入失败 | `recordEvent()` 捕获异常，去列重插 + `Log::warn`，事件不丢 |
| 有人拿 `is_bot` 绕过 | `validate()` + `knownField()` 双拦截，并配测试锁死 |
| 误判真人（假阳性） | 行为分阈值 50 且只影响统计标注，不影响任何内容下发，误判代价可控 |
