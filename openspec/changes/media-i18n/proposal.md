# Proposal: media-i18n

## Problem

媒体平台多语言场景需「同一素材按语言出 alt 文案 / 本地化封面 / 本地化文件名」，但当前 `media_assets` 表**无 `locale` 列**（`migrations/005_response_pool.sql` 只定义 ref/name/mime 等），媒体不分语言版本。`I18n` 已支持条目按语言取版本（`pickEntryVersion`），但媒体无对应 `pickMediaVersion`。

## Goals

1. `media_assets` 加 `locale` 列（TEXT nullable，NULL=默认版，约定同 `entries.locale`）
2. `I18n::pickMediaVersion(siteId, ref, lang, defaultTag)`：命中该 lang 媒体版 → 回落默认版（locale NULL）→ 回落该 ref 任意 active 版（与 `pickEntryVersion` 同构）
3. `Asset::byRef` / `Render` 媒体 alt 按语言选（访客语言上下文 → 选对应 locale 媒体版的 alt/name）
4. `media_create`/`media_update` API + 后台媒体管理接受 `locale` 参数
5. 兼容：`media_assets.locale` NULL 的旧媒体零回归（按默认版处理）

## Non-Goals

- 不做媒体自动翻译（alt 文案按语言手工维护，AI 翻译另开）
- 不做媒体多语言 UI 可视化（后台媒体列表加 locale 筛选即可）
- 不改条目 i18n（已有 `pickEntryVersion`，不动）

## Scope

- 迁移 `26_media_i18n.sql`：`media_assets` 加 `locale` 列（nullable）+ 索引 `ix_media_assets_locale`
- `I18n.php`：`pickMediaVersion`（按语言取媒体版，回落默认）
- `Repo`/`Asset`：`byRef` 接受可选 `locale` 过滤；`Render` 媒体 alt 按访客语言选
- `Api`/`Admin` 媒体管理：`locale` 参数（create/update/列表筛选）
- 测试 `tests/media_i18n_test.php`：locale 列 + pickMediaVersion 回落链 + alt 按语言 + 兼容（NULL）

## Success

- 媒体平台建 `ref=hero, locale=ja` 的日文封面版 + `locale=NULL` 默认版 → 日本访客看日文 alt，其它访客看默认
- `hreflang` 与媒体 locale 联动（同一素材多语言版出 alternate）
- 旧媒体（locale NULL）行为不变（零回归）
