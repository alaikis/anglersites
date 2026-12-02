# 规格：影分身（doppelganger）

## ADDED Requirements

### Requirement 1：分身池（response_groups 语义升级）
系统 SHALL 将 `response_groups` 作为「影分身池」使用：一个池 = 一道池条件 + 一种挑法 + 一池分身。

#### Scenario: 池条件不满足整池跳过
- **GIVEN** 池 `google` 的条件是 `utm_source == google`
- **WHEN** 访客以 `utm_source=facebook` 进入
- **THEN** 该池整体不参与挑选，不会因池内某条分身条件宽松而命中

#### Scenario: 池条件满足才在池内挑
- **GIVEN** 池 `google` 条件满足且池内有 2 条健康分身
- **WHEN** 解析发生
- **THEN** 只在池内挑一台，绝不跨池挑选

### Requirement 2：挑法 policy
系统 SHALL 支持 4 种池内挑法，非法值一律回落 `weighted`。

#### Scenario: failover 走主备
- **GIVEN** 池 `policy = failover`，主分身 `priority=200`、备 `priority=100`
- **WHEN** 主分身健康
- **THEN** 固定返回主分身；主分身熔断时返回备分身

#### Scenario: least_fail 绕开常挂的分身
- **GIVEN** 池 `policy = least_fail`，分身 A `fail_streak=5`、分身 B `fail_streak=0`
- **WHEN** 两者都未熔断
- **THEN** 优先返回 B

#### Scenario: weighted 按权重轮换
- **GIVEN** 池 `policy = weighted`，A 权重 300、B 权重 100
- **WHEN** 不同种子采样
- **THEN** 两条都会出现，且 A 出现次数显著多于 B

### Requirement 3：同一访客不飘
系统 SHALL 用签名粘性 cookie `dfid` 作为分身选择的主锚点；同一访客重复访问 MUST 落到同一分身。

#### Scenario: 首次访问绑定并下发 cookie
- **GIVEN** 访客无 `dfid`
- **WHEN** 首次命中分身 X
- **THEN** 写 `doppel_sticky` 绑定，并 `Set-Cookie: dfid`（签名、`HttpOnly`、`SameSite=Lax`）

#### Scenario: 再次访问不重算
- **GIVEN** 访客带有效 `dfid`，绑定分身 X，`X` 的条件仍成立
- **WHEN** 刷新页面或更换网络
- **THEN** 仍返回 X，不按新 IP 重算

#### Scenario: cookie 丢失降级重算
- **GIVEN** 访客无 `dfid` 或签名失效
- **WHEN** 解析发生
- **THEN** 按降级链（cookie → ip → ua → lang → session）取第一个可用标识，并记录 `seed_degraded`

### Requirement 4：种子维度可配
系统 SHALL 允许槽级配置 `seed_json`，`cookie` 若启用 MUST 排在链首。

#### Scenario: 只留 cookie
- **GIVEN** `seed_json = ["cookie"]`
- **WHEN** 无 cookie
- **THEN** 回退到会话级标识，绝不退化为跨访客共享的固定值

#### Scenario: IP 必须归一
- **GIVEN** 种子维度 `ip`，访客 IPv4 `1.2.3.4` / IPv6 `2001:db8::1`
- **WHEN** 计算种子
- **THEN** IPv4 按 `/24`、IPv6 按 `/64` 归一后再哈希

### Requirement 5：健康熔断与兜底
系统 SHALL 在连续 3 次失败后把分身降级 300 秒，成功一次清零。

#### Scenario: 熔断后流量转移
- **GIVEN** 分身 A 连续失败 3 次
- **WHEN** 池内还有健康分身 B
- **THEN** 流量全部转给 B

#### Scenario: 整池不可用不出空白
- **GIVEN** 池内全部分身都处于降级
- **WHEN** 解析发生
- **THEN** 仍返回候选（或兜底池/本体），不返回空内容

### Requirement 6：血缘一层
系统 SHALL 用 `responses.parent_id` 表达「本体 ← 替身」，只允许一层。

#### Scenario: 禁止分身再派生
- **GIVEN** 分身 B 的 `parent_id = A`
- **WHEN** 试图让 C 的 `parent_id = B`
- **THEN** 拒绝并报错

#### Scenario: 禁止跨槽
- **GIVEN** 本体 A 在槽 `s1`
- **WHEN** 在槽 `s2` 建分身指向 A
- **THEN** 拒绝并报错

### Requirement 7：来源分身（搜索 / UTM）
系统 SHALL 支持以 `utm_source`、`utm_medium`、`utm_campaign`、`referrer_host` 作为池条件做来源分池，并在事件与 `explain` 中可诊断。

#### Scenario: 按 UTM 分池
- **GIVEN** 池 `fb` 条件 `utm_source == facebook`
- **WHEN** 访客以 `?utm_source=facebook` 进入
- **THEN** 命中 `fb` 池

#### Scenario: 按搜索结果域名分池
- **GIVEN** 池 `search` 条件 `referrer_host in [google.com, www.google.com, bing.com]`
- **WHEN** 从 Google 搜索结果点进来
- **THEN** 命中 `search` 池

#### Scenario: 来源不当种子
- **GIVEN** 访客已有 `dfid` 绑定分身 X
- **WHEN** 他从广告落地页再次进入（来源变了）
- **THEN** 仍返回 X，来源变化不影响粘性

### Requirement 8：不做审核规避
系统 MUST NOT 提供识别审核员/爬虫后返回不同内容的判定字段或模式。

#### Scenario: 无审核判定字段
- **WHEN** 检查 `responses` / `response_groups` / `Context`
- **THEN** 不存在 `is_reviewer`、`is_auditor`、`user_agent_raw` 之类字段
