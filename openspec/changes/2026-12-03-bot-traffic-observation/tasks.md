# 任务清单：机器流量观测

## 1. 判定引擎

- [x] 新增 `app/Bot.php`：`KINDS`、`PLATFORMS`、`GENERIC_BOT`、`RDNS_SUFFIX`、`SUSPECT_THRESHOLD`
- [x] `detect(ua, server, ip, rdns)` 三层判定，返回 `kind/score/reasons/platform/verified/is_human`
- [x] `verify()` 反向 DNS + 正向回验，可选 `data/bot-ranges.json`
- [x] `behaviorSignals()` 权重累计
- [x] `isMachine()` / `label()` / `explain()` / `flush()`

## 2. 上下文接入

- [x] `Context.php` 顶部 `require_once __DIR__ . '/Bot.php'`
- [x] `botClass()` 委托 `Bot::detect()`，老调用方仍得 `human/search_bot/other_bot`
- [x] 新增 `Context::bot()`，`static $memo` 缓存，`BOT_RDNS` 控制反向 DNS
- [x] `Context::FIELDS` 移除 `is_bot` 并写注释

## 3. 条件隔离

- [x] `Conditions::MACHINE_FIELDS` 常量
- [x] `validate()` 命中即报错，文案写明"只能用于统计剔除与流量排查"
- [x] `knownField()` 双保险拦截

## 4. 数据与写读

- [x] `migrations/008_bot_observation.sql`：4 列 + 索引
- [x] `ResponsePool::recordEvent()` 写入 4 列 + 老库降级重插 + `Log::warn`
- [x] `recentEvents()` 增 `$onlyHuman`
- [x] `ResponsePool::botStats()` 聚合

## 5. 后台

- [x] `Admin::responses()` 注入 `botStats($sid, 7)`
- [x] `views/pages/responses.php` 顶部"流量构成（近 7 天）"卡片，含真人占比、档位、抓取方
- [x] 卡片固定标注"只做统计剔除，不参与内容分发"
- [x] 流水表新增"流量"列，`title` 挂原因
- [x] 卡片移到 grid 之前，槽为空也可见

## 6. CLI

- [x] `log --human=1`
- [x] `bot:stats --site= --days=`
- [x] `bot:check --ua= [--ip=] [--rdns=0]`
- [x] `bin/response.php` / `bin/variant.php` 删除上下文 `is_bot`
- [x] `--bot` 保留兼容但忽略并提示
- [x] 帮助文本补充"流量观测"三行与用途提醒

## 7. 测试与验证

- [x] 新增 `tests/bot_test.php`（48 断言）
- [x] `tests/admin_test.php` 增 2 条面板断言（34 passed）
- [x] `scripts/verify.sh` 纳入 `bot_test`
- [x] 全量 PHP lint 0 失败
- [x] 回归：compliance / variant / entry_page / response / doppel / admin 全绿

## 8. 文档

- [x] 修订 `docs/design/2026-12-02-conditional-content-and-streaming-ssr.md`（字段白名单、Context 采集项、§5.5 结论）
- [x] 新增 `docs/handover/2026-12-03-bot-traffic-observation.md`
- [x] openspec change：proposal / design / tasks / specs / verify-report
