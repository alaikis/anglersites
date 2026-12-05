# soul-test-panel delta spec

## ADDED Requirements

### Requirement: 前台条件测试面板的激活边界
系统 SHALL 仅在站点 `preview_enabled` 开启、当前用户角色为 `owner` 或 `admin`、且预览请求携带有效 HMAC 签名（`__pv`/`__sig`，TTL 内）时，在前台渲染条件测试面板；普通访客、未签名或签名过期请求 MUST 完全不渲染面板，行为与无面板时一致。

#### Scenario: 授权管理员带有效签名访问预览

- **WHEN** owner/admin 通过后台同源 `/preview/{slug}/...` 通道携带有效签名的预览请求访问前台
- **THEN** 页面渲染前台条件测试面板

#### Scenario: 普通访客访问真实前台

- **WHEN** 未携带预览签名的普通访客请求同一前台页面
- **THEN** 页面不渲染条件测试面板，渲染结果与无面板时完全一致

#### Scenario: 签名过期或被篡改

- **WHEN** 预览请求的 `__pv`/`__sig` 超过 TTL 或签名校验失败
- **THEN** 面板不渲染，且不改变页面任何线上判定

### Requirement: 前台内嵌面板注入位置与形态
系统 SHALL 在前台渲染管线 `PublicSite::render()` 中、当 `Preview::isActive()` 为真时，向页面 `<body>` 后注入一个顶部固定工具条（`Preview::adminbar()`）与底部合规提示条（`Preview::banner()`）；顶部面板 SHALL 默认收起诊断抽屉，仅显示站点名、"预览模式"标识与当前模拟上下文摘要。

#### Scenario: 预览态页面同时具备顶部面板与底部提示条

- **WHEN** 授权预览请求渲染前台页面
- **THEN** 页面顶部出现固定工具条，底部出现"不写入统计"合规提示条
- **AND** 顶部面板默认收起诊断抽屉

#### Scenario: 顶部面板展示当前模拟上下文摘要

- **WHEN** 模拟条件包含地区、设备、语言、来源、UTM、实验桶
- **THEN** 顶部面板展示这些维度的摘要文本，且全部经 HTML 转义

### Requirement: 分身分层链路的完整诊断
系统 SHALL 在面板诊断区展示当前模拟条件下完整分层链路的求值结果：站点合规门禁 `Gate` 决策（decision/reason/geo_mode/rating）、`Souls` 列表、以及 `entry`/`block`/`tag`/`field` 各类变体；每个分身与变体 MUST 标注 `conditional`（是否有条件）、`matched`（条件是否命中）、`effective`（是否无条件或命中且启用）、`status`，并提供逐条件原因（`field op want（实际 got）`）。

#### Scenario: 查看命中的分身与变体

- **WHEN** 站点配置了命中当前模拟条件的 Souls 与 entry/block/tag/field 变体
- **THEN** 诊断区按 Gate、Souls、各类变体分组展示，命中的项标注为命中/生效

#### Scenario: 查看未命中的变体原因

- **WHEN** 某变体的条件未命中当前模拟上下文
- **THEN** 该项标注为未命中，并展示未命中的具体条件（字段、操作、期望值与实际值）

### Requirement: 模拟条件的无状态切换
系统 SHALL 允许在面板内通过预设（`Preview::presets()`）与自定义条件切换模拟上下文，切换 SHALL 以携带新 HMAC 签名的无状态 GET 请求跳转到 `Preview::urlFor()` 生成的预览 URL，复用现有 `/preview/{slug}/...` 通道，不新增写端点。

#### Scenario: 切换预设条件

- **WHEN** 管理员在面板中选择一个预设（如 iPhone Safari、北京·中国）
- **THEN** 页面跳转到按新模拟条件生成的预览 URL，页面内容与面板摘要按新上下文更新

#### Scenario: 条件切换不产生写操作

- **WHEN** 管理员切换模拟条件
- **THEN** 系统不新增写端点调用，不写入访问统计与 A/B 真实桶

### Requirement: post 页面的条目编辑直达
系统 SHALL 在预览路径匹配 `/post/{slug}` 且能通过 `Entries::publicFind()` 定位到具体条目时，在面板中提供"编辑此条目"链接，指向 `/admin/s/{site}/entries/{id}`；无法定位条目的路径 MUST 不显示该链接。

#### Scenario: post 详情页提供编辑链接

- **WHEN** 预览路径为 `/post/{slug}` 且对应条目存在
- **THEN** 面板提供"编辑此条目"链接，指向该条目的后台编辑页

#### Scenario: 首页或列表页不提供编辑链接

- **WHEN** 预览路径为首页或归档列表页，无法定位单一编辑条目
- **THEN** 面板不显示"编辑此条目"链接

### Requirement: 面板的安全红线
系统 SHALL 确保面板只展示访客可见维度，MUST NOT 展示 `is_bot`、`risk_score`、审核员判定等机器判定字段，MUST NOT 提供任何审核规避入口；所有插值输出 MUST 经 `Str::h()` 转义，富 HTML MUST 经 `Render::sanitizeHtml()` 净化。

#### Scenario: 面板不泄露机器判定字段

- **WHEN** 渲染面板诊断区
- **THEN** 输出中不包含 `is_bot`、`risk_score` 及审核员判定字段

#### Scenario: 面板输出转义

- **WHEN** 模拟上下文或分身/变体标签中包含特殊字符
- **THEN** 面板输出的对应文本经 HTML 转义，不产生脚本注入
