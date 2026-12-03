# 交付说明：机器流量观测（可判定 / 只观测 / 不参与分发）

- 日期：2026-12-03
- 分支：`main`
- 迁移：`008_bot_observation.sql`（已 apply，schema 32 表）
- 定位一句话：**能判定访客是真人还是机器，但判定结果只用于统计剔除与流量排查，绝不决定下发什么内容。**

## 一、为什么限定在这个范围

老板的原话是"需要可判定，但是不用于内容应付，而是优化分析和流量剔除"。落地时把这条线写进了代码，而不是只写在文档里：

| 能做 | 不做 |
| --- | --- |
| 后台看真人/机器构成、真人占比 | 按机器身份切换落地页内容 |
| 看谁在抓（Google/Bing/Meta/OpenAI…）、抓了多少、最后一次来的时间 | 识别"这人是广告平台审核员"并给他看另一套 |
| 报表剔掉爬虫，算干净的转化与 PV | 提供 `is_reviewer / is_auditor` 字段 |
| 排查异常扫站、可疑流量 | 机器判定进入 Conditions 条件表达式 |

原因很实在：一旦条件能按 `is_bot` 分流，产品就具备"给爬虫一套、给真人一套"的能力，这在 Google Ads 是审查规避，在 Meta 是独立违规项，代价是封号、支付风控、域名拉黑。所以这次把 `is_bot` 从条件白名单里**移出去了**，并用 `Conditions::MACHINE_FIELDS` 显式拒绝，而不是靠"恰好不在白名单里"这种脆弱约束。

至于审核员：技术上基本不可靠。平台审核多来自真实住宅 IP、普通 Chrome、正常交互，和真实用户数据同构。硬猜只会得到一堆假阳性，所以干脆不做。

## 二、判定怎么做

`app/Bot.php`，三层，按可信度从高到低：

### 1. UA 声明（快，但可伪造）

`PLATFORMS` 表覆盖 Google、Bing、Yandex、Baidu、DuckDuckBot、Applebot、ByteDance、Meta、Twitter、LinkedIn、Slack、Telegram、WhatsApp、Discord、Pinterest、OpenAI、Anthropic、各类 SEO 工具、Amazonbot、常见监控器。另有 `GENERIC_BOT` 兜底：`bot/crawler/spider/scraper/headless/curl/wget/python-requests` 等。

### 2. 反向 DNS / 官方网段自证（唯一较高可信）

对声明自己是 Googlebot/Bingbot 之类的 UA，做 PTR 查询 + 正向回验（`RDNS_SUFFIX` 覆盖 Google/Bing/Yandex/Baidu/Apple 的可信后缀），或读可选 `data/bot-ranges.json` 官方网段。通过 → `verified_bot`；不通过 → 保持"仅凭 UA 自报"，分数不抬升。

反向 DNS 默认开启，`BOT_RDNS=0` 可关（离线或 DNS 慢的环境）。

### 3. 行为信号（抓"假装真人"的）

`behaviorSignals()` 按 `Sec-Fetch-*` 缺失、`Accept-Language` 缺失、`Accept: */*`、`HTTP/1.0`、`HEAD` 请求、`Accept-Encoding` 异常、headless marker、UA 过短等累计权重，达到 `SUSPECT_THRESHOLD = 50` 记为 `suspect_bot`。

### 档位

`human / verified_bot / search_bot / preview_bot / declared_bot / suspect_bot`，另有 `unknown` 表示迁移前老数据（不偷偷算进真人）。

中文标签统一走 `Bot::label()`，后台表格与 CLI 共用。

## 三、落到哪里

### 事件表（`response_events` 新增 4 列）

| 列 | 说明 |
| --- | --- |
| `bot_kind` | 档位 |
| `bot_score` | 0-100 可信度 |
| `bot_reason` | 命中规则，逗号分隔 |
| `bot_platform` | 抓取方（google/bing/meta/openai…） |

索引：`idx_response_events_bot (site_id, day, bot_kind)`。

统计口径写在迁移注释里：`bot_kind='human'` 看真人，`<>'human'` 看机器，`GROUP BY bot_kind` 看构成。

### 写入口

`ResponsePool::recordEvent()` 里调用 `Context::bot()`（静态缓存，一次请求只判一次），写入上面四列。老库没跑 008 时自动降级：去掉 bot 列重插一次并 `Log::warn('response_event_bot_columns_missing')`，不让事件本身丢失。

### 读出口

- `ResponsePool::botStats($siteId, $days)` → `total / human / machine / human_ratio / kinds / platforms`
- `ResponsePool::recentEvents($siteId, $limit, $onlyHuman)` → `$onlyHuman=true` 只看真人

## 四、条件系统的硬隔离

`app/Conditions.php`：

```php
public const MACHINE_FIELDS = ['is_bot','bot_kind','bot_score','bot_reason','bot_platform','is_reviewer','is_auditor'];
```

- `validate()` 命中直接报错：**"属于机器判定，只能用于统计剔除与流量排查，不允许作为内容分流条件"**
- `knownField()` 也拦一道，防绕过 validate 直接调用
- `Context::FIELDS` 已移除 `is_bot`，注释写明"机器判定字段刻意不在其中"
- `bin/response.php` / `bin/variant.php` 的上下文构造里删掉 `is_bot`；`--bot` 参数保留但忽略并提示，老脚本不会突然报错

## 五、怎么看（后台 + CLI）

### 后台

`/admin/s/{slug}/responses` 页面顶部新增"流量构成（近 7 天）"卡片：总访问 / 真人 / 机器 / 真人占比 + 档位明细 + 按抓取方明细（次数、最后一次来抓的时间）。卡片右上角固定写着一行：**只做统计剔除，不参与内容分发**。

"最近命中流水"表新增"流量"列，鼠标悬停看命中原因。

### CLI

```bash
php bin/response.php log --site=<id|slug> --limit=30 --human=1
php bin/response.php bot:stats --site=<id|slug> --days=7
php bin/response.php bot:check --ua="Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)" --ip=66.249.66.1
php bin/response.php bot:check --ua="curl/8.4.0" --rdns=0
```

`bot:check` 输出示例：

```
判定：搜索引擎（未验证）（分 70） · google · ua:google, verify:no_ip
档位：search_bot（可信度 70/100）
自证：未通过校验，仅凭 UA 自报
用途提醒：该结果只用于统计剔除与排查，不能作为内容分流条件。
```

## 六、验证

| 套件 | 结果 |
| --- | --- |
| compliance_test | PASSED |
| variant_test | PASSED |
| entry_page_test | 49 PASS |
| response_test | 87 PASS |
| doppel_test | 71 PASS |
| bot_test（新） | 48 PASS |
| admin_test | 34 passed（含新增 2 条面板断言） |
| PHP lint（app/bin/public/views/tests/scripts 全量） | 0 failure |
| migrate | 008 已 apply |

`scripts/verify.sh` 已纳入 `tests/bot_test.php`。

测试里除了判定档位，还专门锁死隔离边界：`is_bot/bot_*` 不在 `Context::FIELDS`、`knownField()` 返回 false、`validate()/assert()` 抛明确错误、正常字段与 `query.*` 照旧可用。

## 七、上线

1. 拉代码；
2. `php bin/migrate.php`（跑 008，加 4 列 + 1 索引，纯 ADD COLUMN，不锁表）；
3. 无新增环境变量。`BOT_RDNS` 可选，默认开；DNS 不稳的机器设 `BOT_RDNS=0`，只靠 UA + 行为信号。
4. 老数据 `bot_kind=''` 会在后台显示"未判定"，属正常，不做回填。

## 八、后续可选

- `data/bot-ranges.json` 定期同步官方 IP 段，把 `verified_bot` 的可信度再提一档；
- 报表侧按 `bot_kind='human'` 出"干净 PV/转化"，与现有 `analytics_*` 口径对齐；
- 若某天想加"可疑流量告警"，直接读 `botStats()['platforms']` 环比即可，不需要动分流逻辑。
