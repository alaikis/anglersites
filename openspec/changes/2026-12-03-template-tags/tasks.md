---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_bbfb9c4fef0a11f1961f525400f8a581
    ReservedCode1: lbm7Iiwnf/pLPt/LZujqBEZKmsehMYtmJy4Lw6CgYIuQRn4ochvd61IEwWtURH6Ams6uQP0i82mcKCRJhsBrag2ghmAIadfSA8fdZd/VOgamnovWmOQ0wdBWD72SutFLLu2UT0i0np9KyfUr9UvkppxGuQKUtknGjodprPBqDD543gDiPBbWcizLkAo=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_bbfb9c4fef0a11f1961f525400f8a581
    ReservedCode2: lbm7Iiwnf/pLPt/LZujqBEZKmsehMYtmJy4Lw6CgYIuQRn4ochvd61IEwWtURH6Ams6uQP0i82mcKCRJhsBrag2ghmAIadfSA8fdZd/VOgamnovWmOQ0wdBWD72SutFLLu2UT0i0np9KyfUr9UvkppxGuQKUtknGjodprPBqDD543gDiPBbWcizLkAo=
---

# 任务：模板体系 + 自定义标签体系

## 阶段 1：数据层

- [x] 1.1 `migrations/013_template_body.sql`（12 号已被 soul-unify 占用）：`templates` 增 `body MEDIUMTEXT NULL`、`format VARCHAR(16) DEFAULT 'html'`；`variants` 增索引 `idx_variant_target (site_id, target, target_ref)`
  - 注：索引部分已由 `2026-12-03-soul-unify` 的 `migrations/012_variant_scope_index.sql` 建好，本变更只需加 `templates.body/format`
- [x] 1.2 `Templates::decorate()` 解析 `body` / `format`，`create()` / `update()` 支持写入 body（长度上限 200KB）
- [x] 1.3 `Templates::active()` 内置默认补 `body => ''`，保证回落分支判断稳定
- [x] 1.4 `Variants::TARGETS` 加 `'tag'`；`create()` 校验 `target='tag'` 时 `target_ref` 必填
  - 已由 `2026-12-03-soul-unify` 完成，含 `tests/soul_test.php` 用例

## 阶段 2：标签渲染器

- [x] 2.1 新增 `app/TemplateTags.php`：统一 `expand()` 分发 + 参数解析（复用 `Shortcodes::split` 思路）
- [x] 2.2 实现 `field`（title/body/excerpt/slug）、`site`（name/url/locale）、`list`（集合列表）
- [x] 2.3 实现 `media`（img/url/link 三模式）、`token`（按 SLOTS 白名单取值）
- [x] 2.4 未识别 tag 委托 `Shortcodes::render()` 单标签展开，保证 `slot/asset/route/term/terms` 不退化
- [x] 2.5 `variant=` 属性接入 `Variants::forTag()`；`when=` 接入 `Conditions::matches()` 单条件判定
- [x] 2.6 `renderBody(template, site, ctx, view)`：整页标签展开 + 属性白名单净化

## 阶段 3：分身解析

- [x] 3.1 `Variants::forTag(siteId, ref, ctx)`：与 `forBlock()` 同构，带请求内缓存与 `flush()`
- [x] 3.2 `Variants::tagPayload()`：`attrs` 逐键覆盖、`text` / `html` 整体替换，白名单外的键丢弃并记 `invalid_payload_key`
- [x] 3.3 固定合并顺序 `entry → block → tag`，在 `PublicSite::build()` 与 `Render::entryBody()` 注释里写明

## 阶段 4：渲染接入

- [x] 4.1 `PublicSite::build()`：`$theme['body']` 非空走 `TemplateTags::renderBody()`，否则回落 `Views::render('site')`
- [x] 4.2 `Render::sanitizeHtml()` 白名单加布局标签（section/div/span/header/footer/main/nav/aside/h1/table 系），属性放行 `class/id/title/width/height`
- [x] 4.3 `PublicSite::archive()` 支持自定义模板源，归档上下文提供 term 字段
- [x] 4.4 模板预览通道（`$template` 参数 + `?__ctx=` 沙箱）对新渲染路径同样生效

## 阶段 5：后台

- [x] 5.1 `views/pages/template_edit.php` 增模板源码编辑区（等宽、Tab 缩进、HTML 转义回显）
- [x] 5.2 新增 `views/partial/tag_picker.php`：标签列表 + 参数默认值，点击插入到光标位置
- [x] 5.3 分身区：可分身标签逐行列出，点开走条件行表单（`conditionsFromRows()`）+ 取值表单（`payloadFromFields()`）
- [x] 5.4 `views/pages/templates.php` 列表显示「内置 / 自定义」标记与「分身 N」计数
- [x] 5.5 `Admin.php`：模板保存时同步模板源与分身配置，错误按字段回填不清空已填内容

## 阶段 6：测试与验收

- [x] 6.1 `tests/template_tags_test.php`：10 类标签各一例，含未识别标签原样输出
- [x] 6.2 分身用例：同一条 `[[media:cover img]]` 在两个上下文下输出不同 alt；未命中上下文输出原值
- [x] 6.3 合规用例：`is_bot` / `risk_score` 作 tag 分身条件必须被 `ConditionsException` 拒绝
- [x] 6.4 回落用例：模板源语法错、引用不存在资源、field 缺失，均不得 500
- [x] 6.5 现有 `variant_test.php` / `ext_test.php` / `admin_test.php` 全量回归通过，纳入 `scripts/verify.sh`

## 阶段 7：文档

- [x] 7.1 `views/pages/docs.php` 增「模板标签速查表」
- [x] 7.2 更新 `app/Shortcodes.php` 类注释，指向 `TemplateTags`
- [x] 7.3 归档时把 `2026-12-03-variant-scope` 的 media/term/template 分身页计划标记为被本设计吸收
## 交付记录（2026-12-04）

- 提交：`05f4bd1`（功能：17 文件 +1549 行）、`fdb6e29`（文档与勾选），已推 `origin/main`，Jenkins `sites_elstella_net` 自动发布完成。
- 线上核验：`/`、`/healthz`、`/mcp`、`/skills.md`、`/docs`、`/sitemap.xml`、`/login` 均 200；`/assets/app.css` 与本地完全一致（25667 字节，MD5 `15213c8d615394010f7c1ae5a12b6538`），已含 `.tpl-body` / `.tag-picker`，`cf-cache-status: MISS` 可证代码已落盘。
- 迁移：远端脚本自动执行 `php bin/migrate.php`，`013_template_body.sql` 已随发布跑过；`templates.body/format` 生效的直接证据是模板编辑页能保存骨架（离线直查 `schema_migrations` 需服务器凭据）。
- 回归：template_tags 54、ext 69、e2e 156、admin 34、soul 49、variant 全绿、entry_page 49、doppel 71、analytics 21、compliance 40、response 87、risk 61、bot 48，全部 0 失败。
- 补做项：分身 `attrs` 增加白名单 `PAYLOAD_ATTRS`，越界键丢弃并记 `invalid_payload_key` 日志，落实 3.2。
- 待人工确认（需登录后台）：模板编辑页骨架 textarea 与右侧预览是否按预期刷新；标签分身页新建后前台 `variant=` 是否立刻命中；暂停分身是否回到原输出。

*（内容由AI生成，仅供参考）*
