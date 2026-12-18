---
impetus_change: html-slot-editor
role: technical-design
status: draft
---

# 技术设计：条目 HTML 元素化编辑（命名槽位提取 + 写回）

## 意图

当前条目（如 `hero-fb`）的 `body` 存的是**一整段手写原始 HTML**，要改一句文案 / 一个价格 / 一个按钮都得碰标签源码，不"傻瓜式"。本能力让系统**自动把这段 HTML 里的可编辑元素提取成一组命名槽位字段**，用户改字段 → 系统把改动**精准写回对应元素**（只动被改槽位，其余 HTML 原样保留），实现"提取 element、傻瓜改、可替换"。

## 已定的三个决策（用户逐一点选）

1. **定位方式**：幂等注入 `data-el-slot="<key>"` 属性。提取时给可编辑元素加该属性（已存在则复用），写回按锚点定位——最稳、可重复、不影响前台渲染。
2. **作用范围**：**通用能力 + 默认槽位规则**。所有条目都能提取；首版默认规则集覆盖 `hero` / `hero-home` 等常见区块（`h5l-*` 命名空间等）。
3. **暴露面**：后台"元素化编辑"面板 **+ MCP 工具**（`entry_slots_extract` / `entry_slots_apply`），智能体/AI 也能一键改。

## 约束与边界

- 服务端渲染用既有 `Render::sanitizeHtml`；写回只替换**文本节点 / 白名单属性**（`href`/`src`/`alt`/`title`/`value`），不改标签结构，防注入与改崩整页。
- 提取器纯字符串/正则，不依赖 DOM 扩展（可 CLI 测试），与 `HtmlAssets` 同风格。
- 锚点注入幂等：已带 `data-el-slot` 的元素复用原值；不重复加、不改动其它属性。
- 保存走既有 `Entries::update`（`_rev` CAS）；写回的 `body` 仍是字符串 HTML，兼容现有渲染管线（`Templates` body / `Render::entryBody`）。
- 无 schema 变更：槽位定义存进条目 `data_json` 的 `_slots`（JSON），随条目走，不新增表。
- 不碰 `.env`/`data/`；遵循发布纪律（单一发布链）。

## 0. builder-check 结论与修订（已并入本文档）

- **持久化阻断项已解决**：`Entries::update` 走 `validate` 会丢弃未声明字段，故**不存 `_slots`**。槽位是纯派生数据：每次进编辑页从 `body` 重新 `extract` + 注入锚点（幂等）。`body` 是唯一事实源，无 schema、无持久化分叉。
- **首版限制叶子元素 + `<a>`/`<img>`**（`.h5l-*` 规则全满足，均为叶子）；"含嵌套标记的 `<p>` 文本段"的通用兜底**推迟**，避开 depth-walking 正则（最高危点）。
- **锚点属性命名 `data-as-slot`**（避开 Elementor 已占用的 `data-el-*` 前缀；该属性本就会被 sanitize 在输出侧剥掉，冲突只是表观）。
- **复用 `HtmlAssets::parseAttrs`**（把它从 private 提为 public，不复制正则）。
- **sanitize 语义**：输出侧剥 `data-as-slot`，存储侧保留；`extract` 幂等重注入、`apply` 对已剥锚点的 HTML 也能重注入后定位。测试补"对 sanitizer 剥离后 HTML 的 apply"用例。

## 1. 核心：`app/HtmlSlots.php`（新）

### 默认槽位规则（首版，按 CSS 选择器匹配，仅叶子 + a/img）
```
h5l-hero（.h5l-hero 命中时启用整组）：
  title    .h5l-title            text   主标题
  eyebrow  .h5l-eyebrow          text   眉标（保留 [[site:name]] 等占位）
  lead     .h5l-lead             text   副标题
  btn1     .h5l-btn-primary      link   主按钮（text + href）
  btn2     .h5l-btn-line         link   次按钮（text + href）
  social   .h5l-social-text      text   社交证明
  card1/2/3 .h5l-card-N 子槽位（均叶子）：
     .h5l-tag       text   标签
     .h5l-card-name text   名称
     .h5l-card-price text  价格
通用兜底（未命中 h5l 时，仍仅叶子/a/img）：
  首个叶子 <h1>/<h2>/<p> → title/lead；<a> → link 列表；<img> → image 列表
```
- 每个槽位产出：`{ key, label, selector, kind: text|link|image, value, attrs?: {href|src|alt} }`。
- `link`：`<a>` 的文字与 `href` 同提取同写回；`image`：`<img>` 的 `src`/`alt`。
- **首版不处理"内含嵌套标签"的元素**（遇到则跳过该候选，不做 depth-walking）。

### 方法
- `extract(string $html, array $rules = self::defaultRules()): array` — 按规则扫描**叶子/a/img**元素，命中即注入锚点 `data-as-slot="<key>"`（已带同名锚点则复用、不重复注入，**幂等**；锚点被 sanitizer 剥过也按规则重注入）。返回 `{ slots, html_anchored }`。
- `apply(string $html, array $values): array` — 输入当前 HTML + `{key => value}`；先确保锚点存在（缺则按规则重注入），再**按锚点定位局部替换**该叶子/`<a>`/`<img>` 的文本或 `href/src/alt`，其余字节原样；返回 `{ html, changed, missing }`（`missing` = 定位不到的 key，**不瞎改**）。
- 定位用"找 `data-as-slot="k"` 的开标签 → 叶子则到闭标签 / `<a><img>` 就地"做**局部替换**，绝不全页盲替。

## 2. 后台：`Admin.php` + 视图

- 新增端点（须先于动态段注册）：
  - `GET /admin/s/{site}/entries/{id}/slots` → 读该条目 `body`，`HtmlSlots::extract`，返回 `{slots, html}`；若条目已有 `_slots` 定义则按其渲染。
  - `POST /admin/s/{site}/entries/{id}/slots` body `{values:{...}, rev, html}` → `HtmlSlots::apply` 写回 `body`，把槽位定义存 `_slots`，走 `Entries::update`；409 时带新 rev 重取。
- `entryEdit`（`?basic=1` 基础表单页）顶部加 **"元素化编辑" Tab**：左侧字段列表（按 kind 渲染 text/textarea/链接），右侧**实时预览**（套用站点 tokens/CSS，`data-el-slot` 高亮定位）。
- 视图 `views/partial/slot_editor.php` + `public/assets/slots.js`（提取→渲染字段→改值→预览高亮→保存）。
- 复用 `Views::admin` 外壳与 `Str::h` 转义。

## 3. MCP：`Mcp.php`

- `entry_slots_extract { site, entry }` → 返回 `{ slots, html_anchored }`。
- `entry_slots_apply { site, entry, values, rev? }` → 写回，返回 `{ changed, missing, rev }`。
- 与后台共用 `HtmlSlots` + `Entries::update`，逻辑一致。

## 4. 测试

- `tests/html_slots_test.php`（CLI）：用 hero-fb 真实 HTML 断言 extract 命中 title/lead/btn1/btn2/social/3×卡片；apply 改 title 后其余标签原样、锚点保留；link 类改 href；missing 正确；幂等（二次 apply 不重复加锚）。
- 全量 `scripts/verify.sh`（当前 PASS 156）保持通过。

## 5. 发布

- 全量测试通过 → bump `VERSION`（+1 小版本）→ 提交推 main → GitHub Actions release → 用 `deploy_opt.py` 同步线上 vintedl.live（SHA 校验 → tar 备份 → PHP 解包只覆盖运行目录 → chown → migrate → 重启 → 校验）。

## 非目标（首版不做）
- 可视化拖拽重排槽位（保持"改值"语义，不动布局）。
- 自动学习任意未知页面结构（首版用默认规则集 + 兜底；自定义规则留到后续）。
- 图片/视频媒体的智能替换（那由 `HtmlAssets` 已有工具负责，本能力只管文本/链接类槽位；二者可组合）。
