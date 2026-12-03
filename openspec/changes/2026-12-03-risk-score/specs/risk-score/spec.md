---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_ea150102eeb511f1a20652540072b1e8
    ReservedCode1: JJw4YCXcGjgE1++R0kcqX4heBWp0jnczINftps1taXRp9PsS3w4g5CzvdiVGc8bDHPn6DG1q/MCekSwSkWGd6BNKIlOjGcQZKK5d0kaGceyc838FhQFKLn4buxkvkUO4wRApb+DKLz2vLrUUx7KT5X+U4Nr4G5NM4/c+xD2QY4+vxzjqVCdeEkasmSI=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_ea150102eeb511f1a20652540072b1e8
    ReservedCode2: JJw4YCXcGjgE1++R0kcqX4heBWp0jnczINftps1taXRp9PsS3w4g5CzvdiVGc8bDHPn6DG1q/MCekSwSkWGd6BNKIlOjGcQZKK5d0kaGceyc838FhQFKLn4buxkvkUO4wRApb+DKLz2vLrUUx7KT5X+U4Nr4G5NM4/c+xD2QY4+vxzjqVCdeEkasmSI=
---

# 规格：风险分观测（risk-score）

## ADDED Requirements

### Requirement: 事件风险分

系统 SHALL 在每次响应事件写入时计算一个 `0-100` 的风险分与分档，并随事件持久化，用于流量质量统计与异常排查。

#### Scenario: 正常浏览器导航

- **WHEN** 请求头完整（含 `Sec-CH-UA`、`Accept`、`Accept-Language`）、UA 为正常 Chrome、机器判定为 `human`、同 IP 摘要最近无异常密度
- **THEN** `risk_band` 为 `low`，`risk_score` 低于 30

#### Scenario: 自报家门的机器

- **WHEN** UA 声明为无头浏览器或脚本、机器判定为 `declared_bot`
- **THEN** 判定层贡献基础分 35，`risk_band` 至少为 `medium`

#### Scenario: 疑似伪装真人

- **WHEN** 机器判定为 `suspect_bot`
- **THEN** 判定层贡献 55，叠加其它层后进入 `medium` 或 `high`

#### Scenario: 分档边界

- **WHEN** 总分为 0-29 / 30-64 / 65-100
- **THEN** `band` 分别为 `low` / `medium` / `high`，中文分别为 低风险 / 中风险 / 高风险

#### Scenario: 老数据未评分

- **WHEN** 事件产生于 009 迁移之前，`risk_band` 为空串
- **THEN** 统计口径将其计入 `unknown`（未评分·老数据），不回填

### Requirement: 打分可解释

系统 SHALL 为每次打分输出分项构成，使任何分值都能追溯到具体信号。

#### Scenario: 分项与总分一致

- **WHEN** 读取某条事件的 `risk_parts`
- **THEN** 各分项之和（封顶 100）等于 `risk_score`

#### Scenario: 分项命名可读

- **WHEN** 查看分项
- **THEN** key 以层前缀标识：`bot`（判定层）、`hdr:*`（请求特征层）、`beh:*`（行为层）、`fp:*`（弱指纹层）

### Requirement: 行为层信号

系统 SHALL 基于同一 IP 摘要在 10 分钟窗口内的请求节奏识别异常密度、扫站与高错误率。

#### Scenario: 高频刷站

- **WHEN** 同一 `ip_hash` 在 10 分钟内请求 ≥30 次
- **THEN** 出现 `beh:burst_30`（≥100 次时为 `beh:burst_100`）

#### Scenario: 扫站

- **WHEN** 同一 `ip_hash` 在 10 分钟内请求 ≥15 次且涉及 ≥10 个不同路径
- **THEN** 出现 `beh:sweep`

#### Scenario: 错误密集

- **WHEN** 同一 `ip_hash` 在 10 分钟内 ≥10 次请求且 4xx/5xx 占比 ≥50%
- **THEN** 出现 `beh:error_heavy`

### Requirement: 服务端弱指纹

系统 SHALL 生成一个服务端弱指纹摘要用于"换 IP 不换设备"的粗筛，且该摘要 MUST NOT 保存 UA 明文。

#### Scenario: 稳定性

- **WHEN** 同一组请求头与同一 /24 网段内换 IP
- **THEN** `fp_weak` 保持一致

#### Scenario: 区分性

- **WHEN** UA 变化或跨 /24 网段
- **THEN** `fp_weak` 变化

#### Scenario: 换 IP 粗筛

- **WHEN** 同一 `fp_weak` 在 60 分钟内出现 ≥3 个不同 `ip_hash`
- **THEN** 出现 `fp:rotating_ips`，加分 10

#### Scenario: 不冒充真指纹

- **WHEN** 任何文档、注释或 CLI 输出提到该指纹
- **THEN** MUST 说明其为服务端弱指纹，不是浏览器端 JS 指纹，也不能当设备号

### Requirement: 观测隔离

风险分与弱指纹 MUST NOT 参与任何内容分流、响应选择或分身策略。

#### Scenario: 条件系统拒绝

- **WHEN** 条件配置中出现 `risk_score` / `risk_band` / `risk_parts` / `fp_weak`
- **THEN** `Conditions::knownField()` 判为未知字段、`Conditions::validate()` 报错、`Conditions::assert()` 抛异常

#### Scenario: 上下文不可见

- **WHEN** 检查 `Context::FIELDS`
- **THEN** 4 个风险字段均不在其中

#### Scenario: 用途提醒

- **WHEN** 执行 `risk:stats` 或 `risk:high`
- **THEN** 输出末尾 MUST 固定提醒"只用于统计剔除与排查，不作为内容分流条件"

### Requirement: 风险分 CLI

系统 SHALL 提供风险分查询与现场打分命令。

#### Scenario: 分布统计

- **WHEN** 执行 `risk:stats --site=<slug|id> --days=N`
- **THEN** 输出已评分条数、平均分、最高分、分档分布与高分加分来源

#### Scenario: 高风险流水

- **WHEN** 执行 `risk:high --site=<slug|id> --limit=N --min=分`
- **THEN** 按分数倒序输出达到阈值的事件，含时间、分数、档位、机器档位、路径、分项

#### Scenario: 现场打分

- **WHEN** 执行 `risk:check --ua="..." --ip=x.x.x.x`
- **THEN** 输出机器判定结果、风险分与档位、分项、弱指纹，且不落库
*（内容由AI生成，仅供参考）*
