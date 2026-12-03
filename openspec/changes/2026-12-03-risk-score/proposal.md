---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_e7839088eeb511f1961f525400f8a581
    ReservedCode1: +/0YiQR1HuI9Js3WYNOnyDJgCSonTl/QOBsGWB4aBkqcmqjxc1Mqbg4iDNW533lUJKx7oP1nAmiW+zsxImRTdlTZzWzKuKRL9C1XeYT/How4E2EamCTQBruFJXCPKhlg9DEXxOpuGh5dCeiwpJK/0Niz7qxMBg3v7Nb5NyDciz1iKO2sdKouJ3fTaLs=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_e7839088eeb511f1961f525400f8a581
    ReservedCode2: +/0YiQR1HuI9Js3WYNOnyDJgCSonTl/QOBsGWB4aBkqcmqjxc1Mqbg4iDNW533lUJKx7oP1nAmiW+zsxImRTdlTZzWzKuKRL9C1XeYT/How4E2EamCTQBruFJXCPKhlg9DEXxOpuGh5dCeiwpJK/0Niz7qxMBg3v7Nb5NyDciz1iKO2sdKouJ3fTaLs=
---

# 风险分观测（C 档）

## 背景

上一轮 `bot-traffic-observation` 把"这次请求是不是机器"做到了可用：`Bot::detect()` 三层判定（UA 声明 / 反向 DNS 自证 / 行为信号），结果落 `response_events`，并且条件系统硬拒绝这批字段。

但"是不是机器"只能回答一半问题。真实场景里更常见的是：一堆请求都判成 `declared_bot`，看不出来哪一条更值得查；或者一批真人 UA 在扫站，档位没触发，节奏却明显不对。老板选了 C 档：把指纹签名、Bot 判定、行为信号合成一个风险分，仍然只写事件流水。

## 目标

- 每次响应事件给出 `0-100` 风险分与分档（低/中/高），落 `response_events`；
- 打分**可解释**：给出分项构成（`risk_parts`），任何一次打分都能说清是哪几层在起作用；
- 分四层来源：判定层（Bot 档位）、请求特征层（自相矛盾的头）、行为层（同 IP 摘要节奏）、弱指纹层（同签名跨 IP）；
- 新增服务端弱指纹 `fp_weak`，用于"换 IP 不换设备"的粗筛；
- 风险字段全部进 `Conditions::MACHINE_FIELDS` 硬拒绝列表；
- 提供 CLI：`risk:stats`（分布）、`risk:high`（流水）、`risk:check`（现场打分）。

## 非目标

- 不做浏览器端 JS 指纹（canvas / webgl / audio / 字体），那需要前端注入与回传，属 B 档；
- 不把风险分或弱指纹放进 `Conditions`，不作为响应或分身的分流条件；
- 不做自动处置（不自动封 IP、不自动切内容、不自动限速）；
- 不做跨会话访客识别，`fp_weak` 不作设备号使用；
- 不识别广告平台审核员（沿用上一轮红线）；
- 不改 `ResponsePool::resolve()` 的内容选择、`dfid` 粘性、seed、policy 等既有分流机制。

## 变更清单

| 文件 | 类型 |
| --- | --- |
| `app/Risk.php` | 新增 |
| `migrations/009_risk_score.sql` | 新增 |
| `tests/risk_test.php` | 新增 |
| `app/ResponsePool.php` | 修改 |
| `app/Conditions.php` | 修改 |
| `bin/response.php` | 修改 |
| `scripts/verify.sh` | 修改 |

## 风险与对策

| 风险 | 对策 |
| --- | --- |
| 每次事件多两次查询（行为层 + 弱指纹层） | 两列都有索引；查询走 `query()` 兜底，失败返回空不影响落库 |
| 老库没跑 009 迁移时插入失败 | `recordEvent()` 原有降级逻辑扩到新 4 列，缺列自动剔除后重试 |
| 分数被误当成"可疑就切内容"的开关 | 字段硬拒绝 + 代码注释 + CLI 输出末尾固定提醒 + 测试锁死隔离边界 |
| 弱指纹被误认为真指纹 | 类注释、交付文档、`risk:check` 输出都写明是服务端弱指纹 |
| 合规风险（终端设备信息） | IP 与指纹都只存 HMAC 摘要，密钥轮换失效；用途限定统计与排查；跨会话识别需事前同意 |
*（内容由AI生成，仅供参考）*
