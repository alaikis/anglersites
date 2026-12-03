---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_bb19c9e0ef0a11f1a20652540072b1e8
    ReservedCode1: rwkaoqY58Gpc48fC8geLu3tbjtCnISaRGErZT7hj+er7JO2pGJgncJmuduRx7Ckri3rpbosR915eGY7eE5DSaWvfPDlOaDt5FHxlxtZguuLIMOsXb8u3VXLhRa6Tj82aoX3hj4pEpcsyt31nZXr85SPsjDdEAqHmy6QounEzH0uQeqqVWDmhRJ1z2nE=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_bb19c9e0ef0a11f1a20652540072b1e8
    ReservedCode2: rwkaoqY58Gpc48fC8geLu3tbjtCnISaRGErZT7hj+er7JO2pGJgncJmuduRx7Ckri3rpbosR915eGY7eE5DSaWvfPDlOaDt5FHxlxtZguuLIMOsXb8u3VXLhRa6Tj82aoX3hj4pEpcsyt31nZXr85SPsjDdEAqHmy6QounEzH0uQeqqVWDmhRJ1z2nE=
---

# 设计：模板体系 + 自定义标签体系

## 1. 三层模型

```
L1 布局 layout   →  head / header / main / footer 的结构骨架
L2 模板 template →  DB 里的模板源文本（HTML + 标签），站级生效
L3 标签 tag      →  展开成真实内容；可带 variant= 挂分身
```

现状对照：

| 层 | 现状 | 本设计 |
| --- | --- | --- |
| L1 | `views/site.php` 硬编码 | 保留为「系统模板」，自定义源缺失时回落 |
| L2 | `templates` 只有 `tokens_json` + `css` | 新增 `body`（模板源）、`format`（html） |
| L3 | `Shortcodes` 只覆盖 slot/asset/route/term/terms | 扩到 10 类，统一参数解析与分身属性 |

关键取舍：**模板源不执行 PHP**。`Views::render` 是 `include` PHP 文件，天生不能给用户编辑；自定义模板走独立的文本渲染通道，与 `Views` 并列，互不影响后台模板。

## 2. 标签语法

沿用现有 `[[tag:ref key=val]]` 形态，向后兼容老标签，不引入第二套括号：

```
[[field:title]]                       当前条目标题
[[field:body]]                        当前条目正文（Portable Text → HTML）
[[field:excerpt len=150]]             摘要，按字数截断
[[list:posts limit=10]]               集合列表，输出 ul.post-list
[[media:cover img alt="首图"]]        媒体资产，img / url / link 三种模式
[[term:category/guides name]]         分类名称
[[term:category/guides list=5]]       分类下文章列表（已有）
[[terms:tag]]                         全部分类/标签（已有）
[[token:accent]]                      模板 token 值（一个标签取任意外观项）
[[site:name]]  [[site:url]]           站点信息
[[slot:main label="免费下载"]]         响应槽（已有）
[[asset:apk-main]]                    资产签名链接（已有）
[[route:spring-promo]]                slug 路由（已有）
```

参数规则沿用 `Shortcodes::split()`：`key=value` 与布尔裸参。新增统一保留参数：

| 参数 | 作用 |
| --- | --- |
| `variant=ref` | 挂分身：ref 指向 `variants.target='tag'` + `target_ref=ref` 的一组变体 |
| `when="条件"` | 内联条件，命中才输出，不命中输出空串（轻量版，不落库） |
| `class=` / `label=` | 输出属性，按标签白名单放行 |

## 3. 分身就是标签属性

这是本设计的核心：不再给媒体库/分类/模板各开一个分身页，而是任何标签都能挂变体。

```
variants 新增 target = 'tag'
  target_ref = 标签 ref（如 'media:cover.alt' / 'token:accent' / 'term:category/guides.name'）
  conditions_json = 条件（复用 Conditions，机器字段被拒）
  payload_json = { "attrs": {"alt": "轻量版"}, "text": "", "html": "" }
```

解析流程（单次请求内缓存，与 `Variants::forEntry` 同构）：

```
TemplateTags::expand(tag, ref, args, site, ctx)
  ├─ 1. 取标签基础值          → field/media/term/token 各自取值
  ├─ 2. 若带 variant=ref      → Variants::forTag(siteId, ref, ctx)
  │      ├─ resolve()：active → priority DESC → 首个命中 → is_fallback → none
  │      └─ 命中：attrs 逐键覆盖，text/html 非空则整体替换取值
  ├─ 3. 若带 when=            → Conditions 单条件判定，不命中返回 ''
  └─ 4. 输出，按标签白名单净化属性
```

合并顺序固定：`entry 分身 → block 分身 → tag 分身`。前者只改 `entry['data']`，tag 只改自己那一个标签的输出，互不覆盖。这样 `variant-scope` 提案里「entry 分身把 media alt 冲掉」的顺序风险自然消失。

## 4. 后台交互（全表单化）

```
模板列表页
  每行：[内置/自定义] 名称 / 主色块 / 分身 N / [编辑] [预览] [应用]

模板编辑页
  ┌ 外观 token 表单（现有 SLOTS 自动生成控件）
  ├ 模板源码编辑区（textarea，等宽字体，带标签高亮）
  ├ 标签插入面板（点一下在光标处插入 [[field:title]]，参数带默认值）
  ├ 分身区：每个可分身标签一行 → 点开弹条件行表单（字段/操作符/值）
  └ 实时预览（复用 PublicSite::build 的 $template 参数，带 ?__ctx= 沙箱）
```

条件行表单复用 `Variants::conditionsFromRows()`，取值表单复用 `Variants::payloadFromFields()`，不新造表单引擎。

## 5. 接入点

- `PublicSite::build()`：`$theme['body']` 非空 → `TemplateTags::renderBody()` 出整页；否则 `Views::render('site')`。两条路共用 `$seo / $menu / $theme_css`。
- `Render::sanitizeHtml()`：白名单加 `section / div / span / header / footer / main / nav / aside / h1 / table 系`，属性只放行 `class / id / title / width / height`，`style` 单独走 `Templates::guardCss` 的核心过滤。
- `PublicSite::archive()`：归档页同样支持自定义源（`target='term'` 视图），标签 `[[field:title]]` 在归档上下文取 term 名称。
- `Shortcodes::render()` 保持不变，`TemplateTags` 内部对未识别 tag 委托给它，老的 `[[slot:]]` 等继续可用。

## 6. 校验与安全

- 模板源长度上限 200KB，超限拒存。
- 保存时：`Render::sanitizeHtml(body)` + `Templates::guardCss()`；标签本身不做净化（原样存），渲染时才展开并净化属性。
- 标签 ref 只能引用本站资源：`Asset::byRef` / `Taxonomy::bySlug` / `Routes::bySlug` 全部带 `siteId`。
- 未识别标签原样输出，不留半截 HTML（沿用现有语义）。
- 缺字段、缺资源、条件解析失败一律返回空串并记 `Log::error`，不 500。

## 7. 与 variant-scope 提案的关系

`2026-12-03-variant-scope` 的「四类对象各开分身页」被本设计收敛为：

| variant-scope 方案 | 本设计替代 |
| --- | --- |
| `target=media/term/template` + 独立分身页 | `target=tag`，分身挂在模板标签上 |
| `Variants::forTarget()` + 渲染前批量替换 | `Variants::forTag()` + 标签展开时按需解析 |
| media/taxonomy/templates 各加入口按钮 | 统一在模板编辑页内配置 |

`variant-scope` 中的迁移索引 `(site_id, target, target_ref)` 与 `forTarget()` 骨架仍被复用，两份 change 不冲突；实施时先落本设计，`variant-scope` 剩余的后台分身页可只保留 entry 一种。
*（内容由AI生成，仅供参考）*
