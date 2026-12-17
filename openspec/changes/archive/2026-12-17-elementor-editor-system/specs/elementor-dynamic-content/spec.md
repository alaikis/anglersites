# elementor-dynamic-content delta spec

## ADDED Requirements

### Requirement: 组件字段动态绑定
统一文档组件 SHALL 支持 `bindings` 字段按组件字段 key 绑定动态数据源；允许 source MUST 限于 `entry_field`、`site_field`、`term_field`、`token`、`template_tag`；key MUST 经白名单与长度校验；绑定解析 MUST 在渲染前进行，缺失/空值/非法 source MUST 回退组件 `data` 字面值，结果 MUST 按目标字段类型经既有清洗（文本/URL/图片/富文本/HTML 等）后再由 `Blocks::renderBlock` 输出；保留键与跨站/越权字段 MUST 被拒绝。

#### Scenario: 绑定条目字段带 fallback
- **WHEN** 组件 `title` 绑定 `entry_field:title`，当前条目有标题或无标题
- **THEN** 有值时渲染条目标题；无值时回退 `data.title` 字面值；值经文本净化

#### Scenario: 非条目数据源
- **WHEN** 字段绑定 `site_field:name`、`token:accent` 或 `template_tag:field:excerpt`
- **THEN** 分别解析当前站点、全局/文档令牌与模板标签结果，输出经相应类型清洗

#### Scenario: 非法绑定被拒或清洗
- **WHEN** 提交未知 source、保留键、越权字段或恶意 URL/HTML
- **THEN** 绑定被丢弃或回退字面值，输出按字段类型清洗，不产生 XSS 或跨站读取

### Requirement: loop 循环容器按集合渲染子节点
统一文档 SHALL 支持 `loop` 结构节点（`settings.collection` 集合 slug、`limit` 1–50、`offset` 0–1000、`order` recent/oldest），按当前站点查询已发布条目（`site_id` 隔离、`status=published`、`deleted_at IS NULL`、locale 匹配当前语言或 NULL 默认），逐项以 `loopItem` 上下文渲染其 `blocks`，无结果时渲染 `empty_blocks`；loop 内 MUST NOT 嵌套 loop；超限 MUST 裁剪或拒绝；查询与渲染 MUST 不写统计、不越过站点/发布状态限制。

#### Scenario: 按集合列出条目
- **WHEN** loop 指向当前站点已发布集合 `posts`、limit=3
- **THEN** 渲染至多 3 个已发布条目对应的子节点，每项上下文字段可被绑定读取

#### Scenario: 空结果与上限
- **WHEN** 集合无已发布条目或 limit/offset 超界
- **THEN** 无条目时渲染 `empty_blocks`；limit 被钳制到 50、offset 钳制到 1000，页面不报错

#### Scenario: 站点隔离与跨站阻止
- **WHEN** loop 指向不存在/其他站点的集合或未发布条目
- **THEN** 不返回其他站点或未发布数据，按无结果降级

### Requirement: 动态绑定的节点条件门控
系统 SHALL 在 section/column/container/template_ref/loop/组件节点上应用 `when` 条件（内联条件数组/JSON 字符串或 `soul:<name>` 灵魂引用），MUST 复用 `Conditions::matches` 且拒绝机器判定字段；条件判定 MUST 使用当前渲染上下文（含 loopItem/entry/term/访客上下文）。

#### Scenario: 条件不命中隐藏节点
- **WHEN** 节点的 `when` 条件在当前上下文不成立
- **THEN** 该节点及其子节点不输出 DOM

#### Scenario: 灵魂条件与机器字段
- **WHEN** 节点 `when="soul:xxx"` 指向激活灵魂且命中，或条件中包含机器判定字段
- **THEN** 命中时正常渲染；机器判定字段被拒绝不生效

### Requirement: 主题模板渲染上下文与动态绑定
主题模板（single/archive/page/header/footer/404）渲染 SHALL 提供对应上下文（当前站点、条目、集合/归档 term、语言、全局/文档令牌）；模板内组件绑定 MUST 能读取当前条目/集合条目（loop 内为 loopItem）与站点/令牌数据；无条目上下文（如 header/footer）时条目类绑定 MUST 回退字面值或空而不报错。

#### Scenario: single 模板绑定当前条目
- **WHEN** single 主题模板内组件绑定 `entry_field:title` 并命中某条目
- **THEN** 渲染使用该条目字段值

#### Scenario: header 无条目上下文
- **WHEN** header/footer 模板内存在 `entry_field` 绑定
- **THEN** 当前无条目时回退字面值或空值，页面正常渲染不报错
