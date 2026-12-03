---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_e933257aeeb511f1961f525400f8a581
    ReservedCode1: IJz4TiUdl8ULOxWmh47HWKlHMaHf6PrVDNmoR9cA/2FLqMbRCm32zop9m1tUccWu2cBlRRrPdlt8VzQqoWfrwB3Q6cjzfyE5M0SWkmsFM79hApoJ/iixnxBj+/hCtg9gDe3trhY3CYkq3EGxL1ueNFIbr59eyiDtQGT7rC2xssN7yNdQWJ1PgQmmfus=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_e933257aeeb511f1961f525400f8a581
    ReservedCode2: IJz4TiUdl8ULOxWmh47HWKlHMaHf6PrVDNmoR9cA/2FLqMbRCm32zop9m1tUccWu2cBlRRrPdlt8VzQqoWfrwB3Q6cjzfyE5M0SWkmsFM79hApoJ/iixnxBj+/hCtg9gDe3trhY3CYkq3EGxL1ueNFIbr59eyiDtQGT7rC2xssN7yNdQWJ1PgQmmfus=
---

# 任务：风险分（C 档）

## 1. 打分核心

- [x] 新建 `app/Risk.php`，定义 `BAND_MEDIUM=30`、`BAND_HIGH=65`
- [x] 判定层：按 `Bot` 档位给基础分（human 0 → suspect_bot 55）
- [x] 请求特征层：`chromium_without_client_hints / no_accept / no_accept_language / http_1_0`，机器档位只取第一条
- [x] 行为层：10 分钟窗口，`burst_100 / burst_30 / sweep / error_heavy`
- [x] 弱指纹层：60 分钟窗口，同 `fp_weak` 跨 ≥3 个 IP 摘要 `rotating_ips +10`
- [x] 总分封顶 100，返回 `score / band / parts / reasons / fp_weak`
- [x] `band()` / `label()` 提供分档与中文口径，未知归 `unknown`
- [x] `fingerprint()` 用 UA/Accept/Accept-Language/Accept-Encoding/Sec-CH-UA/IP 前缀做 HMAC，32 位摘要
- [x] 查询统一走 `query()` 兜底，异常返回空数组，不影响事件落库

## 2. 落库

- [x] 新建 `migrations/009_risk_score.sql`：`risk_score / risk_band / risk_parts / fp_weak`
- [x] 建索引 `idx_response_events_risk(site_id, day, risk_band)`、`idx_response_events_ip(ip_hash, created_at)`、`idx_response_events_fp(fp_weak, created_at)`
- [x] `ResponsePool::recordEvent()` 调 `Risk::evaluate()` 并写 4 列，`risk_parts` 截 255 字符
- [x] 老库降级字段表加入新 4 列，缺列时剔除后重试插入
- [x] `ResponsePool::ipHash()` 改 public，Risk 复用同一摘要口径
- [x] 新增 `ResponsePool::riskStats()`：总量/均值/最高/分档/高分来源，老数据归 `unknown`
- [x] 新增 `ResponsePool::highRiskEvents()`：阈值以上流水，支持 limit / minScore

## 3. 隔离边界

- [x] `Conditions::MACHINE_FIELDS` 加入 `risk_score / risk_band / risk_parts / fp_weak`
- [x] 确认 4 个字段不在 `Context::FIELDS`
- [x] `knownField()` 判 false、`validate()` 报错、`assert()` 抛异常，三条路径均被测试覆盖

## 4. CLI

- [x] `risk:stats --site=<slug|id> [--days=7]`：分布 + 高分来源 + 用途提醒
- [x] `risk:high --site=<slug|id> [--limit=30] [--min=65]`：高风险流水
- [x] `risk:check --ua="..." [--ip=x.x.x.x] [--rdns=0]`：现场打分，展示判定/分项/弱指纹
- [x] `log` 输出增加风险分与档位
- [x] help 文本同步

## 5. 测试

- [x] 新建 `tests/risk_test.php`
- [x] 迁移列与索引存在性
- [x] 分档边界 0/29/30/64/65/100 与 `unknown` 文案
- [x] 可解释性：正常 Chrome 低风险、空 UA 中风险起步、HeadlessChrome 至少中风险、分项和等于总分、封顶 100
- [x] 弱指纹：同请求稳定、换 UA 变、同 /24 换 IP 不变、不含 UA 明文
- [x] 隔离边界：4 字段不进 `Context`、被条件系统拒绝
- [x] 落库与统计：4 列写入、`riskStats()` 分档和等于总量、`highRiskEvents()` 阈值过滤
- [x] 行为信号：模拟同 IP 摘要 30 条 flood，出现 `beh:burst_30/beh:sweep/beh:error_heavy` 并抬高分数
- [x] `scripts/verify.sh` 纳入 `risk_test`

## 6. 验证与发布

- [x] `php -l` 全部改动文件无语法错误
- [x] `php bin/migrate.php` 成功应用 `009_risk_score.sql`
- [x] `risk_test` 通过 61 / 失败 0
- [x] 全量回归：`response_test` 87/0、`bot_test` 48/0、`doppel_test` 71/0、`ext_test` 69/0、`variant_test` 68/0、`admin_test` 34/0、`compliance_test` 40/0
- [x] 本地真实流水冒烟：`risk:stats`、`risk:high`、`risk:check` 输出正常
- [x] 交付文档 `docs/handover/2026-12-03-risk-score.md`
- [x] 提交 `0f4ead8` 并推 main
- [x] 推送后 `sites.elstella.net/healthz` 200（Jenkins 部署链路自动执行迁移）

## 7. 明确不做

- [x] 不做浏览器端 JS 指纹（B 档）
- [x] 风险分不进 `Conditions`、不参与内容分流
- [x] 不做自动处置、不做跨会话识别、不识别审核员
*（内容由AI生成，仅供参考）*
