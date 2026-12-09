# Proposal: template-tags-doc

## Problem

模板标签体系（`TemplateTags` + `Shortcodes`）已完善——16 种标签 + `variant`/`when` 通用参数 + 安全净化 + 未识别保留，比 WordPress shortcode 更现代（不执行 PHP、条件显示、分身覆盖）。**但 skills.md 未覆盖标签调用**，智能体/小白拿到 skills.md 只会调 `template_create` 传 `body`，不知道模板源能写哪些 `[[tag]]`、怎么写、`variant`/`when` 怎么用，也缺多语言操作说明。

## Goals

1. skills.md 补「模板标签速查」：16 种标签（模板源 5 + 正文通用 5 + 通用参数 2 用法）调用格式 + 参数 + 示例
2. skills.md 补「多语言说明」：I18n 现有能力（语言解析优先级 / 按语言取条目 / hreflang 自动 / 后台多语言面板）+ 智能体建多语言站点流程
3. skills.md 标注「媒体多语言限制」：当前 `media_assets` 无 `locale` 维度，媒体 alt/封面不分语言版本（需 media-i18n 变更扩展）
4. 3 个可直接抄的模板 body 骨架示例（默认文章页 / 落地页 hero+list+cta / 归档页）

## Non-Goals

- 不改 `TemplateTags`/`Shortcodes` 引擎（已完善，零行为回归）
- 不做媒体多语言代码扩展（另开 `media-i18n` 变更，本变更仅文档标注限制）
- 不做模板 body 可视化编辑器

## Scope

- `app/Controllers/Mcp.php` `skillDoc`：新增「模板标签」+ 「多语言」章节
- 测试 `tests/skills_doc_test.php`：断言 skills.md 含 16 标签 + variant/when + 多语言 + 媒体限制标注（文档回归）

## Success

- 智能体读 skills.md 能写出含 `[[field:title as=h1 variant=hero-title]]`、`[[list:posts limit=5]]`、`[[token:accent]]`、`[[media:cover]]`、`when="device=mobile"` 的模板 body
- 小白照 3 个 body 骨架示例改文案即出可用模板
- 多语言站点操作有说明（建 locale 版条目 → 自动 hreflang → /{lang}/ 前缀路由）
- 标签引擎不变（零回归）
