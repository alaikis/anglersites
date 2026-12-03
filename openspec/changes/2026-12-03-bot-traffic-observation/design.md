# 设计：机器流量观测

## 1. 判定管线

```
请求 → Context::bot()（static memo，一次请求一次判定）
        ├─ 1. UA 声明      Bot::declared($ua) → [platform, kind, 命中词] | null
        ├─ 2. 自证         Bot::verify($ip, $platform) → PTR + 正向回验 / data/bot-ranges.json
        ├─ 3. 行为信号     Bot::behaviorSignals($server) → 权重累计
        └─ → array{kind, score, reasons[], platform, verified, is_human}
```

判定顺序与降级：

1. UA 命中 `PLATFORMS` 且自证通过 → `verified_bot`（高分）
2. UA 命中但自证不通过（无 IP / PTR 不符）→ 保持声明的 `search_bot` / `preview_bot` / `declared_bot`，分数不抬升，`reasons` 记 `verify:no_ip` 或 `verify:mismatch`
3. UA 空 → `declared_bot`（`reason: empty_ua`）
4. UA 未命中但行为分 ≥ 50 → `suspect_bot`
5. 其余 → `human`，无信号时 `reasons = ['no_signal']`

`score` 是 0-100 的可信度，不是"机器概率"，只用于后台排序与排查，不参与任何逻辑分支。

## 2. 数据模型

`migrations/008_bot_observation.sql`：

```sql
ALTER TABLE response_events ADD COLUMN bot_kind     TEXT    NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN bot_score    INTEGER NOT NULL DEFAULT 0;
ALTER TABLE response_events ADD COLUMN bot_reason   TEXT    NOT NULL DEFAULT '';
ALTER TABLE response_events ADD COLUMN bot_platform TEXT    NOT NULL DEFAULT '';
CREATE INDEX IF NOT EXISTS idx_response_events_bot ON response_events (site_id, day, bot_kind);
```

纯 ADD COLUMN + 索引，SQLite 下不重写表。默认值 `''` 让老数据自然落到"未判定"，不做回填。

## 3. 条件系统硬隔离（核心）

```php
// app/Conditions.php
public const MACHINE_FIELDS = [
    'is_bot', 'bot_kind', 'bot_score', 'bot_reason', 'bot_platform',
    'is_reviewer', 'is_auditor',
];
```

三层防护：

| 层 | 行为 |
| --- | --- |
| `Context::FIELDS` | 不含 `is_bot`，条件字段白名单天然排除 |
| `Conditions::validate()` | 命中 `MACHINE_FIELDS` → 明确错误："属于机器判定，只能用于统计剔除与流量排查，不允许作为内容分流条件" |
| `Conditions::knownField()` | 命中 `MACHINE_FIELDS` → 直接 false，防绕过 validate |

设计取舍：为什么不用"恰好不在白名单"这种隐式约束？因为白名单会被人好心加回去，而显式拒绝 + 报错文案能把意图留在代码里，谁改都得先看到那句话。

## 4. 写入与读取

写入：`ResponsePool::recordEvent()` 在构造 `$row` 时 `Context::bot()` 展开四个字段。降级路径——插入失败且错误涉及 bot 列时，去掉四列重插 + `Log::warn('response_event_bot_columns_missing')`，保证事件不丢。

读取：

| 方法 | 用途 |
| --- | --- |
| `recentEvents($siteId, $limit, $onlyHuman = false)` | 流水；`$onlyHuman=true` → `bot_kind='human'` |
| `botStats($siteId, $days = 7)` | 聚合 `total/human/machine/human_ratio/kinds/platforms`，`platforms` 带 `count` 与 `last` |

`botStats` 里老数据 `bot_kind=''` 归 `unknown`，不并进真人——报表口径宁可少算，不可算错。

## 5. 后台

`/admin/s/{slug}/responses` 顶部（grid 之外，槽为空也显示）：流量构成卡片。

- 四个数：总访问 / 真人 / 机器 / 真人占比
- 档位表：档位、次数、占比（`Bot::label()` 出中文）
- 抓取方表：平台、次数、最近一次时间
- 卡片头部固定文案：`只做统计剔除，不参与内容分发`

流水表新增"流量"列，`title` 挂 `bot_reason` 方便排查；空档位显示"未判定"。

## 6. CLI

| 命令 | 说明 |
| --- | --- |
| `log --site= --limit= --human=1` | 最近流水，真人口径 |
| `bot:stats --site= --days=7` | 站点流量构成 |
| `bot:check --ua= [--ip=] [--rdns=0]` | 现场判定单个 UA，含 `Bot::explain()` 与什么信号命中 |

`bin/variant.php` / `bin/response.php` 的上下文构造删除 `is_bot`；`--bot` 参数保留解析但忽略，输出提示"机器判定只用于统计剔除，不能决定内容"，避免老脚本硬崩。

## 7. 边界（写进代码注释，也写进文档）

- 不判定"审核员"：平台审核多来自真实住宅网络 + 普通浏览器 + 正常交互，与真实用户同构，硬猜只会假阳性；
- 任何按机器身份切换内容的路径都不提供，`MACHINE_FIELDS` 是这条线的闸门；
- 判定结果出错的最坏后果是统计多算/少算几条机器流量，不会影响用户看到什么。

## 8. 测试策略

`tests/bot_test.php`（48 断言）：

- 表结构与索引存在；
- 六类 UA 的档位断言：空 UA、Chrome、Googlebot、curl、HeadlessChrome、伪装 Chrome 的 headless；
- `Bot::explain()` 出中文档位；
- 隔离断言：`Context::FIELDS` 不含、`knownField()` false、`validate()/assert()` 报错、正常字段与 `query.*` 仍可用；
- 落库断言：`ReflectionMethod` 调 `recordEvent()`，检查四个 bot 列写入；
- 统计断言：插真人/机器样本后验 `botStats()` 与 `recentEvents(..., true)`；
- 末尾按 `path` 前缀清理测试数据。

`tests/admin_test.php` 增 2 条：页面含"流量构成"与"真人占比"；页面含"只做统计剔除，不参与内容分发"。
