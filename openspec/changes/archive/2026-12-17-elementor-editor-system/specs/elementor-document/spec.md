# elementor-document delta spec

## ADDED Requirements

### Requirement: 统一 Elementor 文档模型
系统 SHALL 提供 `ElementDocument` 统一文档 v2（`sections[].columns[].blocks[]`），组件节点复用现有 16 种块类型，并支持结构节点 `container`、`template_ref`、`loop`；文档 MUST 经服务端规范化与白名单校验后存储与渲染；旧 `page_designs` 文档与 `entries._blocks` 扁平数组 MUST 通过兼容适配器读取，旧数据 MUST NOT 需要迁移。

#### Scenario: 规范化 v2 文档
- **WHEN** 提交含 section/column/container/组件与 `style`、`responsive`、`when`、`bindings` 的文档
- **THEN** 返回规范化 v2 文档，合法节点与字段保留，未知节点/字段与非法值被丢弃或按白名单裁剪

#### Scenario: 兼容旧 page_designs 文档
- **WHEN** 渲染无 `version` 的旧 `{sections:[...]}` 页设计文档
- **THEN** 文档按 v2 兼容规范化并渲染出与旧版一致的页面结构

#### Scenario: 兼容 entries._blocks 扁平数组
- **WHEN** 读取并保存条目 `data_json._blocks` 扁平块数组
- **THEN** 读取时包装为单 section 单 column 的统一文档，保存时解包回 `_blocks` 数组且块 ID/类型/数据完整保留

### Requirement: 节点上限与嵌套深度
系统 SHALL 强制执行文档上限：section ≤ 100、每 section column ≤ 4、每个 blocks 列表 ≤ 300、文档总节点 ≤ 1000、`container` 嵌套深度 ≤ 3、模板引用嵌套深度 ≤ 5、`loop` limit ≤ 50、entry 文档 ≤ 240000 字节、页设计/模板文档 ≤ 512000 字节；超限 MUST 返回 422 或按定义裁剪，MUST NOT 造成页面 500。

#### Scenario: 超出上限被拒绝
- **WHEN** 提交超过节点/字节上限或嵌套深度超限的文档
- **THEN** 服务端返回 422 错误且不保存；渲染时超限节点被裁剪/跳过且不报错

#### Scenario: 非法嵌套结构降级
- **WHEN** 提交嵌套超过 3 层的 container 或 loop 内再嵌套 loop
- **THEN** 非法节点被拒绝或丢弃并记录诊断，文档其余合法部分仍可保存/渲染

### Requirement: 节点级条件门控与响应式样式
统一文档 SHALL 支持在 section、column、container、template_ref、loop 与组件节点上设置 `when` 条件（内联条件表达式或 `soul:<name>` 引用），复用 `Conditions::matches` 且 MUST 拒绝机器判定字段；节点 SHALL 支持 `responsive.tablet` / `responsive.mobile` 样式覆盖，经同一 `style` 白名单（bg/color/font_size/font_family/line_height/padding/margin/radius/max_width/align）清洗并生成受控媒体查询 CSS。

#### Scenario: 条件命中与跳过
- **WHEN** 节点 `when` 条件在当前访问上下文成立或不成立
- **THEN** 成立时渲染该节点，不成立时跳过整个节点且不输出 DOM

#### Scenario: 灵魂条件引用
- **WHEN** 节点 `when` 为 `soul:<name>` 且对应激活灵魂条件命中
- **THEN** 节点渲染；灵魂不存在或未命中时节点跳过

#### Scenario: 响应式覆盖生效
- **WHEN** 为节点设置 tablet/mobile 样式并渲染前台
- **THEN** 基础样式与响应式 CSS 按设备断点输出，非法值被裁剪且不产生任意 CSS

### Requirement: 统一渲染器与模板引用
系统 SHALL 提供 `ElementRenderer` 统一渲染文档（section/column/container 递归、`template_ref`、`loop`、绑定解析后 `Blocks::renderBlock`）；`template_ref` MUST 按模板 ID 加载同站模板、渲染深度 ≤ 5 且检测循环引用，缺失/未发布/循环模板 MUST 安全降级为空输出并返回诊断；`PageDesign::render` 与 `Render::entryBody` MUST 委托统一渲染器并保留旧回退路径。

#### Scenario: 模板引用内联渲染
- **WHEN** 文档含指向已发布 library 模板的 `template_ref` 并渲染
- **THEN** 被引用模板文档在当前上下文内联渲染并叠加节点自身样式/条件

#### Scenario: 循环或缺失模板降级
- **WHEN** 模板引用形成循环、超过深度 5 或指向不存在/未发布模板
- **THEN** 该引用输出空（编辑器显示占位/诊断）且页面其余部分正常渲染、不递归溢出

#### Scenario: 旧路径委托与回退
- **WHEN** 渲染旧条目 `_blocks` 或旧页设计文档
- **THEN** 经统一渲染器输出与旧渲染一致的语义结构；无 `_blocks` 的条目仍回退原 portableText 正文路径

### Requirement: 全局样式令牌统一解析
系统 SHALL 提供 `DesignTokens` 注册表，保留现有 `Templates::SLOTS` 令牌键名、类型与默认值并可增量扩展；令牌解析优先级 MUST 为：内置默认 < 当前生效主题模板 tokens < 站点设置 `design.tokens` < 文档 `settings_json.tokens`；渲染 MUST 输出受控 `:root`/作用域 CSS 变量且非法值被裁剪。

#### Scenario: 令牌优先级覆盖
- **WHEN** 同一令牌在默认、主题模板、站点全局与文档 settings 中取值不同
- **THEN** 按默认 < 主题 < 站点全局 < 文档覆盖的优先级生效

#### Scenario: 旧站点默认外观不变
- **WHEN** 站点未配置全局 `design.tokens`
- **THEN** 解析结果与现有默认/主题 tokens 行为一致，不改变旧站点外观
