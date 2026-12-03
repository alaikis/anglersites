---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_b9f49920ef0a11f1961f525400f8a581
    ReservedCode1: hmDhEbu4unH1svQMiZxDYhiEX6dd28PnyhlEt2o+eHGVXWtzZO3rlLu41PjhQ5GpRZefk6inPL8/hq9rfsSUJha8eYf9S3XFHUWwOulMVSmz5Zt0cUDQg1KR58IHurvTrKYvJ+gQ99BQtoReigxs6mGEA6rQ9d6QD6+GMpzrGET17unJjBZ5OWJFDKM=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_b9f49920ef0a11f1961f525400f8a581
    ReservedCode2: hmDhEbu4unH1svQMiZxDYhiEX6dd28PnyhlEt2o+eHGVXWtzZO3rlLu41PjhQ5GpRZefk6inPL8/hq9rfsSUJha8eYf9S3XFHUWwOulMVSmz5Zt0cUDQg1KR58IHurvTrKYvJ+gQ99BQtoReigxs6mGEA6rQ9d6QD6+GMpzrGET17unJjBZ5OWJFDKM=
---

# 提案：模板体系 + 自定义标签体系（分身统一承载）

## 背景

分身（variants）现在的能力边界是「条目 + 正文块」，而模板层（Templates）只做 token 换皮：`Templates::SLOTS` 是 12 个外观变量，前台结构写死在 `views/site.php`，注释里也明确「模板不改模板文件结构」。标签层（Shortcodes）能插 `[[slot:]]`、`[[asset:]]`、`[[term:]]` 等，但只在整页 HTML 最后跑一遍，只能出现在「有文本可写」的地方。

于是出现两个卡点：

1. **表现内容的边界画错了**。媒体 alt / 标题、分类名称 / slug / 描述、模板文案 token，这些用户一眼能看到的东西，都无法按条件分身。已有的 `variant-scope` 提案走的是「给每类对象各开一个分身页」，是打补丁的路子——每加一类对象就要加迁移、加页面、加入口。
2. **模板不可编辑**。`key='default'` 只能换色换宽，用户想改页面结构（多一栏、换列表样式、加首屏横幅）就走不通，而项目又不打算引入 Vue/组件化。

本提案把两件事合并成一个抽象：**模板 = 用标签写成的模板源；分身 = 标签上的一个条件属性**。任何「表现内容」在模板里都是一个标签，任何标签都可以带分身，于是分身不再需要按对象开页面。

## 目标

- 模板从「token 换皮」升级为「可编辑的模板源」：DB 存文本模板（HTML + 标签），不执行 PHP，不引入前端框架。
- 标签体系扩为一等公民：`field / list / media / term / terms / token / site / slot / asset / route`，每个标签统一支持 `variant=` 属性。
- `variant=` 指向 `variants` 表中 `target='tag'` 的一组变体（条件 + 取值覆盖），命中即换值，不命中一个字节都不改。
- 后台全部表单化：模板源码编辑区 + 标签插入面板 + 条件行表单，普通用户不写 JSON。
- 内置 `views/site.php` 保留为系统模板，站点没自定义模板源时自动回落，老站点零迁移成本。

## 非目标

- 不做组件化、不做 Vue/React、不引入构建链。
- 不允许模板里写 PHP、SQL、任意函数；标签数据源全部白名单。
- 不改合规红线：分身条件仍只能是 `Context::FIELDS`，`is_bot / bot_score / risk_score / is_reviewer` 等机器判定字段一律进不来（`Conditions::assert` 兜底）。
- 不做跨站点模板复制、不做模板市场。

## 影响面

- 迁移：`migrations/012_template_body.sql`（`templates.body` / `templates.format`，`variants` 的 `(site_id, target, target_ref)` 索引）
- 新增：`app/TemplateTags.php`（标签渲染器，内部委托 `Shortcodes` 兼容旧标签）
- 修改：`app/Templates.php`（body 读写、渲染入口）、`app/Controllers/PublicSite.php`（自定义源优先）、`app/Variants.php`（`forTag()`、target 白名单加 `tag`）、`app/Render.php`（布局标签白名单）
- 视图：`views/pages/template_edit.php`（源码区 + 标签面板 + 条件表单）、`views/pages/templates.php`（模板列表显示「自定义/内置」）、`views/partial/tag_picker.php`（新增）
- 测试：新增 `tests/template_tags_test.php`，纳入 `scripts/verify.sh`

## 风险

- 中。模板源是用户 HTML，必须走 `Render::sanitizeHtml` 严格白名单，否则是 XSS 入口；`<style>`/`class`/`id`/`section` 这类布局标签要在白名单里开口子，但属性仍只放行白名单内的。
- 中。同一请求内 entry 分身与 tag 分身可能同时命中，合并顺序必须固定：`entry → block → tag`，后者只覆盖自己声明的取值。
- 低。回落链路要稳：自定义模板源语法错、字段缺失、标签未识别，一律原样输出或回落系统模板，不能整页 500。
*（内容由AI生成，仅供参考）*
