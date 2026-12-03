---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_e856835aeeb511f1a20652540072b1e8
    ReservedCode1: u6vP9taRC+iKxgtssJ3MVC0IibSYzPpIqNQr5nlQxXMzVGIvVUPK/4db7bjQZGwTEAwBqGbHqupeX9EFx+4Vuq1sO+J0/3CyLUMEZ4Mf/TtVBEK38YZFsVTlauz3v7yYSK1T6dX22Pij50pVpFLc2PkEAT/X66JzI8RhvxBYlJZNdwH6MNUoza90MtA=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_e856835aeeb511f1a20652540072b1e8
    ReservedCode2: u6vP9taRC+iKxgtssJ3MVC0IibSYzPpIqNQr5nlQxXMzVGIvVUPK/4db7bjQZGwTEAwBqGbHqupeX9EFx+4Vuq1sO+J0/3CyLUMEZ4Mf/TtVBEK38YZFsVTlauz3v7yYSK1T6dX22Pij50pVpFLc2PkEAT/X66JzI8RhvxBYlJZNdwH6MNUoza90MtA=
---

# 设计：风险分（C 档）

## 1. 一句话

`Risk::evaluate()` 把四层信号加权成 `0-100` 的分，**只落事件流水**，不进任何内容分流路径。

## 2. 分层与权重

```
score = clamp(0, 100,
      BASE[bot.kind]                                    // 判定层
    + Σ headerSignals(server, bot)                      // 请求特征层
    + Σ behaviorSignals(ip_hash)                        // 行为层（10 分钟窗口）
    + Σ fingerprintSignals(fp_weak, ip_hash)            // 弱指纹层（60 分钟窗口）
)
```

### 2.1 判定层

| 档位 | 基础分 |
| --- | --- |
| `human` | 0 |
| `verified_bot` | 5 |
| `search_bot` | 25 |
| `preview_bot` | 30 |
| `declared_bot` | 35 |
| `suspect_bot` | 55 |

定额、不叠加 `bot_score`，避免同一个信号在判定层和风险层各计一次。

### 2.2 请求特征层

| key | 分 | 条件 |
| --- | --- | --- |
| `hdr:chromium_without_client_hints` | 6 | UA 含 `Chrome/\d+` 但没有 `Sec-CH-UA` |
| `hdr:no_accept` | 8 | `Accept` 为空 |
| `hdr:no_accept_language` | 5 | `Accept-Language` 为空 |
| `hdr:http_1_0` | 5 | `SERVER_PROTOCOL` 为 `HTTP/1.0` |

与 `Bot::behaviorSignals()` 不重叠：那边看的是自动化标记、UA 过短、`Sec-Fetch` 缺失等，这边只看头之间互相矛盾与硬缺失。

机器档位时只取第一条：机器本来就不装浏览器，缺头不该重复罚分。

### 2.3 行为层

单条 SQL 聚合后判三段：

| key | 分 | 条件 |
| --- | --- | --- |
| `beh:burst_100` | 25 | 10 分钟 ≥100 次 |
| `beh:burst_30` | 15 | 10 分钟 ≥30 次（<100） |
| `beh:sweep` | 10 | ≥10 个不同路径且 ≥15 次 |
| `beh:error_heavy` | 10 | ≥10 次且错误占比 ≥50% |

`ip_hash` 为空（无 IP）时跳过整层。

### 2.4 弱指纹层

```
fp_weak = hmac_sha256(UA | Accept | Accept-Language | Accept-Encoding | Sec-CH-UA | IP/24, APP_SECRET)[0:32]
```

同一 `fp_weak` 在 60 分钟内出现 ≥3 个不同 `ip_hash` → `fp:rotating_ips` +10。

IPv4 取前 /24，IPv6 取前 12 字符，这是服务端能做到的粒度。

### 2.5 分档

| 分数 | band | 中文 |
| --- | --- | --- |
| 0-29 | `low` | 低风险 |
| 30-64 | `medium` | 中风险 |
| 65-100 | `high` | 高风险 |
| - | `unknown` | 未评分（老数据） |

## 3. 落库

`migrations/009_risk_score.sql`：

| 列 | 类型 | 用途 |
| --- | --- | --- |
| `risk_score` | INTEGER NOT NULL DEFAULT 0 | 总分 |
| `risk_band` | TEXT NOT NULL DEFAULT '' | 档位 |
| `risk_parts` | TEXT NOT NULL DEFAULT '' | 分项 JSON，截 255 字符 |
| `fp_weak` | TEXT NOT NULL DEFAULT '' | 弱指纹摘要（32 位） |

索引：`(site_id, day, risk_band)`、`(ip_hash, created_at)`、`(fp_weak, created_at)`。

`recordEvent()` 在写事件时调用一次 `Risk::evaluate()`；老库缺列时沿用既有降级路径（剔除新列后重试插入），保证事件不丢。

## 4. 隔离边界（核心约束）

`Conditions::MACHINE_FIELDS` 现含：

```
is_bot, bot_kind, bot_score, bot_reason, bot_platform,
risk_score, risk_band, risk_parts, fp_weak,
is_reviewer, is_auditor
```

`knownField()` 判 false、`validate()` 报错、`assert()` 抛异常，三条路径都锁死。原因与上一轮一致：一旦风险分能决定下发什么内容，这套系统就变成"看人下菜"的能力面，与不做审核规避的边界直接冲突。

## 5. 查询与统计

- `ResponsePool::riskStats($siteId, $days)`：总量、平均分、最高分、分档计数、高分来源（解析 `risk_parts` 前若干条）；
- `ResponsePool::highRiskEvents($siteId, $limit, $minScore)`：阈值以上流水，带 `bot_kind` 与 `risk_parts`，用于排查；
- `risk:check`：不落库，现场给一条虚构/实测请求打分，用于验证规则是否符合预期。

## 6. 性能

- 每条事件增加 2 次索引查询（行为层、弱指纹层），均为覆盖 `WHERE ip_hash/fp_weak + created_at`；
- 行为层窗口 10 分钟、弱指纹窗口 60 分钟，数据量随站点流量线性；低配机器（1C1G）实测无感知；
- 未来若要省：可把行为层聚合改到定时任务算缓存，但当前量级不值得。

## 7. 未做与理由

| 未做 | 理由 |
| --- | --- |
| 浏览器端 JS 指纹 | 需前端注入 + beacon 回传 + `client_fp` 表，属 B 档，1-2 天 |
| 风险分参与分流 | 红线 |
| 自动处置 | 分是观测，处置需人判断 |
| 跨会话识别 | 合规上前提不够，且 `fp_weak` 达不到设备号精度 |
*（内容由AI生成，仅供参考）*
