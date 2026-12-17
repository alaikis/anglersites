# elementor-editor delta spec

## ADDED Requirements

### Requirement: 统一三栏编辑器壳
系统 SHALL 提供统一编辑器视图（`elementor_editor`）与前端模块 `public/assets/elementor.js`，同时用于 `entry_blocks`、`page_design`、`template_library`、`theme_template` 模式；界面 MUST 包含顶栏（设备切换/整页预览/全屏/撤销重做/存为模板/保存/发布）、左面板（组件/结构/模板库）、中央真实画布与右栏检查器；组件/样式/结构控件 MUST 由服务端配置端点元数据驱动，MUST NOT 在前端硬编码重复表单定义。

#### Scenario: 各模式打开编辑器
- **WHEN** 管理员打开条目块、整页设计、模板库或主题模板编辑入口
- **THEN** 返回统一编辑器壳（包含 `window.__ELEMENTOR` 配置注入与 `elementor.js`），按模式加载对应文档、保存地址与可用面板

#### Scenario: 元数据驱动控件
- **WHEN** 编辑器加载配置
- **THEN** 左面板组件目录与右栏 Content 字段控件来自服务端 `defs()`/schema 元数据，新增或调整组件字段无需在编辑器 JS 中逐个硬编码

### Requirement: 服务端同源画布与片段刷新
编辑器画布 SHALL 首屏由服务端统一渲染器输出真实节点 HTML，并在拖拽落位、属性修改或令牌修改后经防抖（约 250ms）调用同源片段渲染端点刷新；片段端点 MUST 校验登录/站点权限/CSRF、限制请求体积并按统一文档规范化后渲染，MUST NOT 写访问统计或改变线上判定；渲染失败时 MUST 保留上一次有效画布并提示错误。

#### Scenario: 修改属性后画布刷新
- **WHEN** 在检查器修改选中节点字段或样式
- **THEN** 防抖后画布以服务端渲染结果更新并保持当前选区，画布输出与前台一致

#### Scenario: 片段端点安全校验
- **WHEN** 未授权、缺少 CSRF 或超限的片段渲染请求到达
- **THEN** 返回 401/403/413/422 错误且不执行渲染或写入数据

#### Scenario: 预览只读
- **WHEN** 编辑器渲染/预览或打开整页预览
- **THEN** 不写入访问统计、不改变线上流量判定、不写审计

### Requirement: 检查器 Content/Style/Advanced 与响应式设备
编辑器右栏 SHALL 提供 Content / Style / Advanced 三个页签并作用于当前选中节点（section/column/container/block/template_ref/loop）；Style 页签 MUST 支持设备切换（桌面/平板/手机），非桌面设备修改写入 `responsive.tablet`/`responsive.mobile`，桌面修改写入基础 `style`；Advanced MUST 提供锚点、`when` 条件、字段绑定、结构节点参数（container/loop/template_ref）；修改 MUST 同步到待提交文档并持久化。

#### Scenario: 按设备写入响应式样式
- **WHEN** 切换设备为手机并修改选中节点字号
- **THEN** 该修改写入节点 `responsive.mobile`，桌面基础样式保持不变

#### Scenario: 高级设置持久化
- **WHEN** 在 Advanced 配置 `when` 条件、绑定或模板引用
- **THEN** 配置写入节点并在保存后生效（渲染遵循统一文档规则）

### Requirement: 画布拖拽、导航器与键盘兜底
编辑器 SHALL 支持从组件面板/模板库拖拽节点到 section/column/container 指定位置、节点跨容器重排与 section/column 排序，并提供放置指示与导航器树；同时 MUST 提供键盘可达的上移/下移/删除/复制与导航器选中操作；保存后的文档顺序 MUST 与画布可见顺序一致。

#### Scenario: 拖拽插入与重排
- **WHEN** 将组件拖入某 column 或 container 的放置位置并保存
- **THEN** 文档树在对应位置插入该节点，保存后渲染顺序与画布一致，原有节点数据完整

#### Scenario: 键盘兜底
- **WHEN** 用户不拖拽而通过键盘或导航器按钮上移/下移节点
- **THEN** 节点顺序同样改变并可保存

### Requirement: 撤销重做、模板插入与存为模板
编辑器 SHALL 提供客户端撤销/重做（至少 50 步快照）；模板库面板 MUST 支持搜索/筛选与插入模板，默认插入 `template_ref` 链接节点，并可选「分离展开」将模板节点复制到当前位置并重映射节点 ID；MUST 支持将选中节点子树或整文档存为 library 模板；画布对缺失/未发布/循环模板 MUST 展示占位与诊断提示而非静默失败。

#### Scenario: 撤销与重做
- **WHEN** 连续修改后执行撤销/重做
- **THEN** 文档状态按历史栈恢复，画布与检查器同步更新且历史步数满足上限

#### Scenario: 插入模板并分离
- **WHEN** 从模板库插入模板（链接）或选择分离展开
- **THEN** 链接模式写入 `template_ref`；分离模式复制模板节点并生成新节点 ID，不保留与源模板的链接

#### Scenario: 存为模板
- **WHEN** 在编辑器中选中节点或整文档并执行「存为模板」
- **THEN** 创建一条 library 模板（draft）并可在模板库/模板面板中检索使用

### Requirement: 保存契约、CAS 冲突与修订
编辑器保存 SHALL 提交完整文档/设置与 `_rev`（条目块用 `rev`/`_blocks_rev`）及 CSRF；对应保存端点 MUST 兼容旧表单重定向与 JSON 响应（编辑器请求返回 JSON）；版本冲突 MUST 返回 409 并在编辑器提示「重新加载最新 / 放弃修改」而不静默覆盖；保存成功 MUST 在 `element_revisions` 写入快照并更新 rev；编辑器 MUST 在存在未保存修改离开页面时提示确认。

#### Scenario: 保存成功
- **WHEN** 编辑器提交合法文档并校验 CSRF 通过
- **THEN** 文档落库、`_rev` 递增、写入修订快照并返回新 rev；编辑器脏标记清除

#### Scenario: 版本冲突 409
- **WHEN** 保存时提交的 rev 与当前数据库版本不一致
- **THEN** 返回 409 与当前 rev，不覆盖已保存内容，编辑器给出重新加载或放弃选择

#### Scenario: 未保存离开提醒
- **WHEN** 文档有未保存修改时用户离开或刷新编辑页
- **THEN** 触发离开确认提示

### Requirement: 旧编辑器迁移与退役
系统 SHALL 将旧入口 URL（整页设计编辑/首页设计、条目块编辑、站点外观模板编辑）统一迁入新编辑器或站点主题新视图，并 MUST 在平价验收后删除旧块编辑器/整页设计器 JS（`blocks.js`、`page_design.js`）、旧模板表单视图与仅旧编辑器使用的路由/partial/样式；现有变体编辑/预览、AI 生成/改写、整页预览、模板标签与模板预览等后端辅助端点 MUST 保留或接入新编辑器。

#### Scenario: 旧 URL 打开统一编辑器
- **WHEN** 访问 `/admin/s/{site}/page-designs/{id}/edit`、`/entries/{id}/blocks` 或 `/templates/{id}`
- **THEN** 页面渲染新编辑器或站点主题新视图并保持原有功能入口，而不是旧编辑器界面

#### Scenario: 旧编辑器资源移除
- **WHEN** 本次变更完成后检查静态资源与旧编辑器视图
- **THEN** `blocks.js`、`page_design.js` 与旧 `template_edit.php` 等旧编辑器实现不再被引用或存在

#### Scenario: 辅助能力保留
- **WHEN** 在新编辑器中打开变体配置、AI 动作或整页预览
- **THEN** 对应既有后端端点/能力仍可用，预览只读

### Requirement: 全局样式令牌编辑面板
编辑器 SHALL 提供全局样式令牌面板（站点全局/当前文档作用域切换），控件由 `DesignTokens` 元数据生成；站点全局保存 MUST 写入站点 `design.tokens` 并全站生效，文档级保存写入文档 `settings.tokens`；修改后画布 MUST 使用新令牌刷新。

#### Scenario: 修改站点全局令牌
- **WHEN** 在全局样式面板修改站点主色并保存
- **THEN** 站点 `design.tokens` 更新，前台与编辑器画布使用新令牌值

#### Scenario: 文档级覆盖
- **WHEN** 在文档作用域覆盖某令牌并保存
- **THEN** 仅该文档输出使用覆盖值，其他文档或站点默认不受影响

### Requirement: 站点外观主题编辑迁移
站点外观模板（`templates` 的 tokens/CSS/body/layout）SHALL 继续可用且改由新视图/统一壳编辑（保留令牌、自定义 CSS、骨架 body 与标签插入、iframe 实时预览），旧 `template_edit.php` 表单 MUST 删除。

#### Scenario: 编辑站点外观模板
- **WHEN** 管理员打开 `/admin/s/{site}/templates/{id}` 或 `/templates/new`
- **THEN** 使用新视图编辑站点 tokens/CSS/body 并实时预览，保存后现有 `Templates::update/create` 逻辑保持生效

#### Scenario: 旧模板表单删除
- **WHEN** 检查后台模板编辑实现
- **THEN** 旧 `template_edit.php` 表单与旧脚本不再被引用或存在
