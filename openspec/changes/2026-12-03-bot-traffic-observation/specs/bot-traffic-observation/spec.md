# 规格：bot-traffic-observation

## ADDED Requirements

### Requirement: 机器流量判定

系统 SHALL 对每个响应事件给出机器流量档位判定，判定结果仅用于统计与排查。

#### Scenario: 官方爬虫自证通过

- **WHEN** 请求 UA 声明为 Googlebot，且来源 IP 的 PTR 属于 `googlebot.com` / `google.com` 且正向回验一致
- **THEN** 档位为 `verified_bot`，`verified = true`，`bot_platform = google`

#### Scenario: UA 自报但无自证

- **WHEN** 请求 UA 声明为 Googlebot，但未提供 IP 或 PTR 校验不通过
- **THEN** 档位保持 `search_bot`，分数不抬升，`bot_reason` 含 `verify:no_ip` 或 `verify:mismatch`

#### Scenario: 伪装真人的无头浏览器

- **WHEN** UA 含 `HeadlessChrome`，或 UA 看似普通 Chrome 但缺少 `Sec-Fetch-*`、`Accept-Language` 等行为信号且权重累计 ≥ 50
- **THEN** 档位为 `suspect_bot`

#### Scenario: 正常访客

- **WHEN** UA 为常规浏览器且行为信号权重 < 50
- **THEN** 档位为 `human`

### Requirement: 判定结果落库

系统 SHALL 在 `response_events` 记录 `bot_kind / bot_score / bot_reason / bot_platform`。

#### Scenario: 老库未迁移

- **WHEN** 数据库尚未应用 `008_bot_observation.sql`，插入含 bot 列的事件失败
- **THEN** 系统去掉 bot 列重插一次并写 `Log::warn('response_event_bot_columns_missing')`，事件不丢失

#### Scenario: 历史数据

- **WHEN** 事件的 `bot_kind` 为空（迁移前数据）
- **THEN** 统计归入 `unknown`，不计入真人

### Requirement: 条件系统硬拒绝机器判定字段

系统 SHALL 拒绝任何以机器判定字段构成的条件，`is_bot` 不得出现在条件字段白名单。

#### Scenario: 保存含 is_bot 的条件

- **WHEN** 条件表达式中 `field` 为 `is_bot` 或任一 `bot_*`
- **THEN** `Conditions::validate()` 返回错误："属于机器判定，只能用于统计剔除与流量排查，不允许作为内容分流条件"

#### Scenario: 绕过 validate 直接查字段

- **WHEN** 直接调用 `Conditions::knownField('is_bot')`
- **THEN** 返回 `false`

#### Scenario: 正常字段不受影响

- **WHEN** 条件使用 `country`、`device`、`utm_source` 或 `query.*`
- **THEN** 校验通过，行为与变更前一致

### Requirement: 观测出口

系统 SHALL 提供后台与 CLI 两个观测出口，且都不得提供内容分发入口。

#### Scenario: 后台流量构成

- **WHEN** 运营打开 `/admin/s/{slug}/responses`
- **THEN** 页面显示总访问、真人、机器、真人占比，按档位与抓取方明细，并显示"只做统计剔除，不参与内容分发"

#### Scenario: 报表剔流

- **WHEN** 执行 `php bin/response.php log --site=<id> --human=1`
- **THEN** 只返回 `bot_kind = 'human'` 的流水

#### Scenario: 现场排查

- **WHEN** 执行 `php bin/response.php bot:check --ua="..." --rdns=0`
- **THEN** 输出档位、分数、命中原因、自证状态，并提示结果只用于统计剔除与排查

## 非目标（不可实现项）

系统 SHALL NOT 提供以下能力：

- 识别广告平台审核员（`is_reviewer` / `is_auditor`）；
- 依据机器判定切换下发内容；
- 依据 UA 原文匹配条件（`user_agent_raw`）。

理由：以上均属审查规避能力面，与产品合规边界冲突。
