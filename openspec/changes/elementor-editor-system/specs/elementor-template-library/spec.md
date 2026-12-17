# elementor-template-library delta spec

## ADDED Requirements

### Requirement: 可复用模板库 CRUD 与复用
系统 SHALL 在 `element_templates` 表（`kind=library`，`type=page|section|container|widget`）存储站点级可复用模板，支持创建、读取、更新（CAS `_rev`）、软删、复制、列出/搜索/按 kind/type/status 筛选；模板 MUST 校验站点归属并使用 `ElementDocument` 规范化 `doc_json`；编辑器 MUST 支持将节点子树或整文档存为模板、插入（`template_ref` 链接）与分离展开（复制节点并重映射 ID）；删除 MUST 为软删并保留修订，缺失模板引用渲染降级并给诊断。

#### Scenario: 创建与列表筛选
- **WHEN** 管理员保存一个 section 模板并在模板库按 type=section 筛选
- **THEN** 模板出现在列表中，`doc_json` 经规范化，且其他站点不可见/不可访问

#### Scenario: 插入链接与分离展开
- **WHEN** 从模板库插入模板到画布，分别选择链接与分离展开
- **THEN** 链接方式写入 `template_ref` 节点并在渲染时解析源模板；分离方式复制节点并生成新节点 ID，不随源模板变化

#### Scenario: 删除与缺失引用
- **WHEN** 删除被 `template_ref` 引用的模板
- **THEN** 模板软删保留修订；引用处渲染为空并在编辑器中显示缺失诊断，其他内容正常渲染

### Requirement: 主题模板与显示条件
系统 SHALL 支持 `element_templates` 中 `kind=theme` 的 `header|footer|single|archive|page|404` 模板，支持显示条件（`conditions_json`：`targets`、`collections`、`entries`、`languages`、`when` 内联/灵魂条件）、优先级（priority 数值小者先）、状态（draft/published）与预览；条件 MUST 经服务端白名单清洗并复用 `Conditions`（拒绝机器判定字段）；主题解析 MUST 仅使用已发布且未删除模板，按条件匹配后依 priority ASC、条件精确度、updated_at DESC、id ASC 确定性选择。

#### Scenario: 条件命中与优先级
- **WHEN** 同一 part 有多个已发布主题模板且当前请求命中其中多条
- **THEN** 按 priority 小者先、条件更精确者优先的确定性顺序选中唯一模板

#### Scenario: 条件不匹配
- **WHEN** 当前请求不满足模板的 targets/collections/entries/languages/when 任一条件
- **THEN** 该模板不被选中，继续尝试下一候选或回退旧渲染

#### Scenario: 非法条件与机器字段拒绝
- **WHEN** 提交非法 target/语言或含机器判定字段的条件
- **THEN** 非法值被裁剪或拒绝，机器字段不生效

### Requirement: 前台主题模板解析与回退
`PublicSite::build` SHALL 按页面上下文（front/page/post/archive/404）解析匹配的已发布 header/footer/single/archive/page/404 主题模板并渲染；命中的 header/footer MUST 注入 `views/site.php` 替代旧 header/footer，命中的 single/archive/page MUST 作为页面主体渲染，命中的 404 模板 MUST 用于不存在页面/集合的 404 响应；未命中 MUST 回退现有路径（首页设计 `home`、模板 body + `[[tag]]`、条目正文渲染、内置 404、旧 `site.php`），`/design/{slug}` 独立输出保持兼容；主题模板预览 MUST 不写统计/不改线上判定。

#### Scenario: header/footer 主题模板命中
- **WHEN** 站点存在匹配当前请求的已发布 header/footer 主题模板
- **THEN** 前台对应位置输出该主题模板渲染结果，其余页面逻辑正常

#### Scenario: single/archive/page 模板与回退
- **WHEN** 条目/页面/归档请求命中或未命中对应主题模板
- **THEN** 命中时主体使用主题模板文档渲染并拿到条目/集合/语言上下文；未命中时回退现有页面渲染路径且结果与变更前一致

#### Scenario: 404 主题模板
- **WHEN** 请求不存在页面且站点存在匹配的已发布 404 主题模板
- **THEN** 返回 404 状态并使用该模板渲染；无模板时使用内置 404 HTML

### Requirement: 文档修订快照与恢复
系统 SHALL 在 `element_revisions` 表为 `template`、`page_design`、`entry_blocks` 保存修订快照（含 `doc_json`/`settings_json`/rev/时间），每个目标 MUST 保留最近 20 条并自动清理更旧记录；后台/编辑器 MUST 能列出修订并恢复，恢复 MUST 经统一规范化与正常保存路径产生新的 rev 与新快照，且需用户确认；站点隔离与权限 MUST 校验。

#### Scenario: 保存生成快照并恢复
- **WHEN** 保存模板/整页设计/条目块文档后查看历史并恢复某条旧修订
- **THEN** 新文档内容等于该旧修订（规范化后），`_rev` 递增并新增一条快照，历史列表保留上限 20 条

#### Scenario: 跨站与权限隔离
- **WHEN** 尝试查看或恢复非当前站点/不存在的目标修订
- **THEN** 返回 403/404 且不修改任何数据
