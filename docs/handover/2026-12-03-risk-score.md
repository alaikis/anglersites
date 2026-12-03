---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_e653a218eeb511f1961f525400f8a581
    ReservedCode1: XspIRFWc1yF6T1N7VRm1cJ+lAfo6YgyP63quk/WHSNnbvNenS6OzH5oXa38yfAxllh/wSylCY6DldRIdSWH1mozyms41V4FnGfCVYLsUe0NnnQifDLGNOIu6DnI41NXYwxwcK6kqzWAPqq4OrJa5pudYWpVG5iMww4Ya6IhY+9JnBD2yqONKwNUvUMw=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_e653a218eeb511f1961f525400f8a581
    ReservedCode2: XspIRFWc1yF6T1N7VRm1cJ+lAfo6YgyP63quk/WHSNnbvNenS6OzH5oXa38yfAxllh/wSylCY6DldRIdSWH1mozyms41V4FnGfCVYLsUe0NnnQifDLGNOIu6DnI41NXYwxwcK6kqzWAPqq4OrJa5pudYWpVG5iMww4Ya6IhY+9JnBD2yqONKwNUvUMw=
---

# 风险分（C 档）：指纹签名 + Bot 判定 + 行为信号合成一个分

日期：2026-12-03 ｜ 分支：`main` ｜ 变更目录：`openspec/changes/2026-12-03-risk-score/`

## 一、结论先说

上一轮的机器判定（`Bot.php`）回答"这是不是机器"。这一轮加的东西回答另一个问题：**这次请求有多可疑，可疑在哪一层**。

- 新增 `app/Risk.php`：把判定层、请求特征层、行为层、弱指纹层四路信号加权成一个 `0-100` 的分，同时给出分项构成，任何一次打分都能说清"为什么是这个分"。
- 新增 `migrations/009_risk_score.sql`：`response_events` 增 4 列（`risk_score / risk_band / risk_parts / fp_weak`）+ 3 个索引。
- 风险分**只写事件流水**：`risk_score / risk_band / risk_parts / fp_weak` 全部进 `Conditions::MACHINE_FIELDS` 硬拒绝列表，不能作为内容分流条件。
- CLI 增 `risk:stats` / `risk:high` / `risk:check`，`log` 输出多两列。

一句话边界：**分高只能"被看见"，不能"被换一套内容"。**

## 二、为什么是"C 档"

上一轮给了三档选择，老板选了 C。三档的差别：

| 档 | 做什么 | 代价 | 本轮取舍 |
| --- | --- | --- | --- |
| A | 只补服务端弱指纹签名 | 半天 | 已并入 C 的第四层 |
| B | 自托管 ThumbmarkJS，前端 JS 指纹回传 | 1-2 天，要改页面 | 未做，见第六节 |
| C | 指纹签名 + Bot 判定 + 行为信号合成 risk score，只写流水 | 半天 | **本轮落地** |

C 的前提是"有分层信号可合"。现在的来源是：`Bot::detect()` 的档位、请求头自相矛盾处、同 IP 摘要的请求节奏、弱指纹跨 IP 情况。浏览器端真指纹（canvas/webgl/audio）不在这套里，所以这轮的"指纹"是**服务端弱指纹**，不是 ThumbmarkJS 那类。

## 三、分怎么算

四层加权，纯加法，不乘系数，便于解释和事后核对。

### 1）判定层（`parts.bot`）

直接用 `Bot::detect()` 的档位给基础分：

| 档位 | 基础分 | 含义 |
| --- | --- | --- |
| `human` | 0 | 看着是真人 |
| `verified_bot` | 5 | 官方爬虫且 PTR 自证通过 |
| `search_bot` | 25 | 自称搜索引擎爬虫，但没有自证 |
| `preview_bot` | 30 | 预览抓取（社交平台取图取标题） |
| `declared_bot` | 35 | 自报家门的一般机器（curl、脚本、无头浏览器） |
| `suspect_bot` | 55 | 疑似伪装真人 |

### 2）请求特征层（`parts.hdr:*`）

只补"自相矛盾"和"该有却没有"的项，不重复 Bot 已计过的信号：

| 信号 | 分 | 说明 |
| --- | --- | --- |
| `hdr:chromium_without_client_hints` | 6 | 自称 Chrome 系却不带 `Sec-CH-UA`：UA 可能是抄的 |
| `hdr:no_accept` | 8 | 完全没有 `Accept`，真浏览器导航必带 |
| `hdr:no_accept_language` | 5 | 缺 `Accept-Language` |
| `hdr:http_1_0` | 5 | `HTTP/1.0`，脚本/探测器常见 |

判定层已经明确是机器时，这一层只取第一条，避免"机器天然不装浏览器"被反复扣分。

### 3）行为层（`parts.beh:*`，窗口 10 分钟）

看同一个 `ip_hash` 最近的节奏：

| 信号 | 分 | 触发条件 |
| --- | --- | --- |
| `beh:burst_100` | 25 | 10 分钟内 ≥100 次 |
| `beh:burst_30` | 15 | 10 分钟内 ≥30 次 |
| `beh:sweep` | 10 | ≥10 个不同路径且 ≥15 次（扫站） |
| `beh:error_heavy` | 10 | ≥10 次里 ≥50% 是 4xx/5xx |

### 4）弱指纹层（`parts.fp:rotating_ips`，窗口 60 分钟）

`Risk::fingerprint()` 用 `UA | Accept | Accept-Language | Accept-Encoding | Sec-CH-UA | IP /24` 做 HMAC-SHA256 取前 32 位。同一签名 60 分钟内跨 ≥3 个 IP 摘要 → `+10`，对应"换 IP 不换设备"。

`fp_weak` 是摘要不是明文，`APP_SECRET` 换了就全失效；它也区分不了同型号同版本的两台机器，只能做粗筛——这一点写在代码注释里，不假装是真指纹。

### 分档

| 分数 | 档 | 中文 |
| --- | --- | --- |
| 0-29 | `low` | 低风险 |
| 30-64 | `medium` | 中风险 |
| 65-100 | `high` | 高风险 |

## 四、改了哪些文件

| 文件 | 改动 |
| --- | --- |
| `app/Risk.php`（新，283 行） | `evaluate()` 四层打分、`band()`/`label()` 分档、`fingerprint()` 弱指纹；查询走 `query()` 兜底，老库缺列不影响落库 |
| `migrations/009_risk_score.sql`（新） | 4 列 + `idx_response_events_risk` / `idx_response_events_ip` / `idx_response_events_fp` |
| `app/ResponsePool.php` | `recordEvent()` 计算并写入风险 4 列；老库降级字段表加入新列；`ipHash()` 由 private 改 public 供 Risk 复用同一摘要口径；新增 `riskStats()`、`highRiskEvents()` |
| `app/Conditions.php` | `MACHINE_FIELDS` 增加 `risk_score / risk_band / risk_parts / fp_weak` |
| `bin/response.php` | 新增 `risk:stats` / `risk:high` / `risk:check`；`log` 多输出风险分与档位 |
| `tests/risk_test.php`（新） | 61 条断言，见第五节 |
| `scripts/verify.sh` | 纳入 `tests/risk_test.php` |

## 五、验证

### 测试

| 套件 | 结果 |
| --- | --- |
| `risk_test`（新） | 通过 61 / 失败 0 |
| `response_test` | PASS 87 / FAIL 0 |
| `bot_test` | PASS 48 / FAIL 0 |
| `doppel_test` | PASS 71 / FAIL 0 |
| `ext_test` | PASS 69 / FAIL 0 |
| `variant_test` | PASS 68 / FAIL 0 |
| `admin_test` | 34 passed / 0 failed |
| `compliance_test` | PASS 40 / FAIL 0 |

`risk_test` 覆盖四类：分档边界（0/29/30/64/65/100 与 `unknown` 文案）、打分可解释（正常 Chrome 低风险、空 UA 中风险起步、HeadlessChrome 至少中风险、分项之和与总分对得上、封顶 100）、弱指纹（同请求稳定、换 UA 变、同 /24 换 IP 不变、不含 UA 明文）、隔离边界（4 个风险字段都不在 `Context::FIELDS`，`knownField()` 否掉，`Conditions::validate()` 报错，`assert()` 抛异常），外加落库与统计（4 列写入、`riskStats()` 分档和等于总量、`highRiskEvents()` 只给阈值以上；模拟同 IP 摘要 30 条 flood 后出现 `beh:burst_30/beh:sweep/beh:error_heavy` 且分数抬升）。

两个首轮失败都是测试自身写错：一条断言把 HeadlessChrome 期望成高风险（实际按档位口径是 41 分中风险，符合设计），一条用了被覆盖的变量导致前后对比错位。测试已改成对口径断言，不是把实现往测试上凑。

### 现场取证（本地库真实流水）

```
$ php bin/response.php risk:stats --site=<e2e 站点> --days=1
站点：E2E 测试站点 124225（近 1 天）
已评分 93 条 · 平均 1.3 分 · 最高 41 分
按风险档：medium 3 / low 90

$ php bin/response.php risk:high --site=<同上> --limit=4 --min=30
2026-12-03T00:52:03Z 41  medium declared_bot  /__risk_test__59123 {"bot":35,"hdr:chromium_without_client_hints":6}

$ php bin/response.php risk:check --ua="... HeadlessChrome/131 ..." --rdns=0
判定：其它机器流量（分 60） · ua:generic, verify:unsupported
风险分：41/100（中风险）
分项：bot +35 · hdr:chromium_without_client_hints +6
弱指纹：a319af0cdf0ab407c1843e80159f1c7a
```

## 六、没做的与为什么

- **浏览器端真指纹（ThumbmarkJS / canvas / webgl / audio）没做**。要前端执行 JS 才拿得到，得在转化页/回调页 async 注入并 beacon 回传，属于 B 档，1-2 天，还要改页面和加一张 `client_fp` 表。当前 `fp_weak` 是服务端签名，替代不了它。
- **风险分不进 `Conditions`**，也不打算进。这是本轮设计的核心约束，不是遗漏。
- **不做跨会话识别**。`fp_weak` 只用于"短时间内换 IP"的粗筛，不当作设备号。要做跨会话必须有一个法律与产品层面都想清楚的同意机制，见第七节。
- **不做自动处置**。没有"高风险自动封 IP / 自动切内容"。分只是观测，处置动作要人看之后再定。

## 七、合规口径（GDPR 视角）

- `fp_weak` 的输入里有终端设备特征（UA、客户端提示）与 IP /24，属于"访问终端设备信息"。用于**流量质量统计与异常排查**可以挂在合法利益（legitimate interest）下，不用于跨会话跟踪就不需要事前同意。
- 一旦要拿它跨会话识别同一访客，需要事前明示同意，并且要有保留期与删除路径。
- 存储侧已经做了两件事：IP 只存 HMAC 摘要（`ipHash()`），弱指纹只存摘要，密钥轮换即失效。保留期建议跟 `response_events` 现有清理策略一致，不要单独延长。

## 八、上线

1. 拉代码；
2. `php bin/migrate.php` —— 跑 `009_risk_score.sql`，4 个 `ADD COLUMN` + 3 个索引，不改既有列；SQLite 加列只改 schema，不重写表；
3. 无新增环境变量；`APP_SECRET` 已存在则直接复用（弱指纹密钥）；
4. 老数据风险分为 `0`、档位默认 `''`，统计里归入"未评分（老数据）"，不回填；
5. 回滚：删 4 列 + 3 索引即可，`ResponsePool::recordEvent()` 遇到缺列会自动降级重试插入，不会把事件写丢。

## 九、后续可选

- 真要上 B 档：转化页 async 注入自托管 ThumbmarkJS，beacon 回传 `client_fp` 落表，再把 `client_fp` 作为第五层信号加进 `Risk`（仍然只进流水）；
- 报表侧按 `risk_band` 出"干净流量"口径，和 `bot_kind='human'` 交叉看，两个口径差得多就说明有伪装爬虫在里面；
- 想把"可疑突增"做成告警：读 `riskStats()['bands']` 环比即可，不用动分流。
*（内容由AI生成，仅供参考）*
