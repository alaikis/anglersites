# conditional-content delta spec

## ADDED Requirements

### Requirement: 限制性内容不得落在共享 SaaS 层

系统 SHALL 在保存站点或条目分级时强制校验：当站点 `deployment_mode` 为 `saas_shared` 时，站点 `rating` 与条目 `rating` 只允许 `general`；违反时拒绝写入并抛 `ComplianceException`，库中既有值保持不变。

#### Scenario: 共享层站点试图设为 restricted

- **WHEN** 对 `deployment_mode=saas_shared` 的站点提交 `rating=restricted`
- **THEN** 保存被拒绝，抛出 `ComplianceException`
- **AND** 该站点在库中的 `rating` 仍为 `general`

#### Scenario: 切换到独立部署后允许分级

- **WHEN** 站点 `deployment_mode` 改为 `tenant_domain` 后再提交 `rating=restricted`
- **THEN** 保存成功，`rating` 写入 `restricted`

### Requirement: 地理规则决定地区内的可见性

系统 SHALL 按 `geo_rules` 对每次前台请求做门禁判定，条目级规则优先于站点级；判定结果只允许 `allow` / `block` / `age_gate` / `notice`。

#### Scenario: 允许地区放行

- **WHEN** 站点配置 `cannabis` 内容并存在 `country=US, region=CA, effect=allow` 规则，访客来自 US-CA
- **THEN** 请求正常渲染站点内容，状态码 200
- **AND** 不写入 `compliance_log`

#### Scenario: 禁止地区返回 451

- **WHEN** 同一站点存在 `country=US, region=UT, effect=block` 规则，访客来自 US-UT
- **THEN** 响应状态码为 451
- **AND** 响应正文不包含条目真实内容
- **AND** `compliance_log` 记录一条 `decision=block`，IP 为摘要而非明文

#### Scenario: 位置未知按最严格处理

- **WHEN** GeoIP 库缺失或无法定位访客位置，且站点 `geo_mode=strict`
- **THEN** 判定为 `block`，`reason=unknown_geo`

### Requirement: 门禁页与真实内容隔离

系统 SHALL 保证门禁页不输出任何条目正文、标题正文、媒体地址；页面带 `noindex`，不引用站点模板与主题资源。

#### Scenario: 年龄门页面

- **WHEN** 访客命中 `effect=age_gate` 规则
- **THEN** 返回的门页只包含规则自定义文案与确认入口
- **AND** 页面源码中检索不到条目正文与站点主题 CSS 链接

### Requirement: 按请求上下文切换内容变体

系统 SHALL 支持为条目、正文块或字段配置条件变体；命中时以变体内容替换展示，未命中时回退原内容。

#### Scenario: 命中优先级更高的变体

- **WHEN** 同一入口存在 priority 90 与 priority 80 两条 active 变体，两条条件都命中
- **THEN** 应用 priority 90 的变体
- **AND** 解析来源为 `variant`

#### Scenario: 全部变体未命中时回退原内容

- **WHEN** 条目下没有任何激活变体，或所有变体条件均不命中且无 fallback
- **THEN** 前台返回原内容，页面与未引入该功能时完全一致
- **AND** 响应头 `X-Variant: none`

#### Scenario: 兜底变体

- **WHEN** 条件变体全部暂停，存在 `is_fallback=1` 的 active 变体
- **THEN** 应用兜底变体，解析来源为 `fallback`

### Requirement: 条件表达式字段白名单

系统 SHALL 只接受白名单字段与允许的操作符；不提供 UA 原文、审核员识别、正则匹配能力。

#### Scenario: 拒绝 UA 原文字段

- **WHEN** 变体条件中使用 `user_agent_raw`
- **THEN** 校验失败，写入被拒绝

#### Scenario: 拒绝顶层 any

- **WHEN** 条件表达式顶层使用 `any`
- **THEN** 校验失败，提示只支持 `all`

### Requirement: 变体内容在正文渲染层生效

系统 SHALL 让条目变体与块级变体走同一条渲染路径：`Render::entryBody()` 先替换块占位再统一转 HTML。

#### Scenario: 块级占位被替换

- **WHEN** 正文块为 `{"type":"variant-slot","ref":"cta"}` 且存在命中 `target_ref=cta` 的块变体
- **THEN** 渲染结果中出现变体内容，原始占位块不出现

#### Scenario: 占位未命中时保留原块

- **WHEN** 占位块无对应变体命中
- **THEN** 该位置留空，其余正文照常渲染
