# 验证报告：机器流量观测

- 日期：2026-12-03
- 分支：`main`
- 提交：见 git log（`feat(response): 机器流量观测…`）
- 迁移：`008_bot_observation.sql` 已 apply

## 一、语法与迁移

| 项目 | 结果 |
| --- | --- |
| PHP lint（app / bin / public / views / tests / scripts 全量） | 0 failure |
| `php bin/migrate.php` | `apply 008_bot_observation.sql`，随后复跑 0 个待应用 |
| schema 表数 | 32 |

## 二、专项测试

| 套件 | 结果 |
| --- | --- |
| compliance_test | COMPLIANCE PASSED |
| variant_test | VARIANT PASSED |
| entry_page_test | PASS: 49 / FAIL: 0 |
| response_test | PASS 87 / FAIL 0 |
| doppel_test | PASS 71 / FAIL 0 |
| bot_test（新增） | BOT PASSED，PASS 48 / FAIL 0 |
| admin_test | 34 passed / 0 failed |

测试在本地内置服务器（`127.0.0.1:8124`，`-t public public/index.php`）下运行，与 `scripts/verify.sh` 流程一致。`scripts/verify.sh` 已追加 `bot_test` 段落。

## 三、隔离边界验证（关键）

`tests/bot_test.php` 中锁死的断言：

1. `is_bot` 不在 `Context::FIELDS`；
2. `bot_kind / bot_score / bot_reason / bot_platform / is_reviewer / is_auditor` 均不在白名单；
3. `Conditions::knownField('is_bot')` 返回 `false`；
4. `Conditions::validate()` / `assert()` 对 `is_bot` 条件抛出明确错误文案；
5. `country / device / utm_source / query.*` 等正常字段校验仍通过。

即：条件系统无法按机器身份分流，不是"恰好不支持"，是显式拒绝且被测试锁住。

## 四、判定档位验证

| 输入 | 期望档位 | 实际 |
| --- | --- | --- |
| 空 UA | declared_bot | 通过 |
| 正常 Chrome UA | human | 通过 |
| Googlebot UA（无 IP / `--rdns=0`） | search_bot + `verify:no_ip` | 通过 |
| curl/8.x | declared_bot | 通过 |
| HeadlessChrome | suspect_bot | 通过 |
| 伪装 Chrome 的 headless | suspect_bot | 通过 |

## 五、落库与统计验证

- `ResponsePool::recordEvent()` 经反射调用后，`response_events` 对应行的 `bot_kind / bot_score / bot_reason / bot_platform` 与判定一致；
- 插入真人 + 机器样本后，`botStats()` 的 `total / human / machine / human_ratio / kinds / platforms` 数值正确；
- `recentEvents($sid, $n, true)` 只返回 `bot_kind='human'`；
- 迁移前空档位数据归 `unknown`，不计入真人。

## 六、后台验证

- 登录后访问 `/admin/s/{slug}/responses` 返回 200；
- 页面包含"流量构成"与"真人占比"；
- 页面包含固定文案"只做统计剔除，不参与内容分发"；
- 卡片位于 grid 之前，当前无槽/未选中槽时同样可见（此前放右侧 `$current` 分支内导致 admin_test 两条断言失败，已修正）。

## 七、CLI 冒烟

```
$ php bin/response.php bot:check --ua="Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)" --rdns=0
判定：搜索引擎（未验证）（分 70） · google · ua:google, verify:no_ip
档位：search_bot（可信度 70/100）
自证：未通过校验，仅凭 UA 自报
用途提醒：该结果只用于统计剔除与排查，不能作为内容分流条件。

$ php bin/response.php bot:stats --site=9JZCPK8M10CMTZ85VAEDX24V6R --days=7
站点：E2E 测试站点 130237（近 7 天）
总访问 0 · 真人 0 · 机器 0 · 真人占比 0%

$ php bin/response.php log --site=9JZCPK8M10CMTZ85VAEDX24V6R --limit=3 --human=1
（暂无流水）
```

帮助文本已补"流量观测"三行与用途提醒。

## 八、结论

- 判定能力：可用（UA + 自证 + 行为三层，六档分级）；
- 用途边界：机器判定被条件系统硬拒绝，只影响统计与排查；
- 回归：既有六套测试全绿，无内容分发路径变更；
- 交付状态：可上线，需执行 008 迁移。
