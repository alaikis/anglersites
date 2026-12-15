# Tasks: media-i18n

## 迁移
- [x] `migrations/26_media_i18n.sql`：`media` + `media_assets` 加 `locale` 列（nullable，NULL=默认版）+ 索引

## I18n 核心
- [x] `I18n::pickMediaVersion`：按语言取媒体版（lang 版 → 默认 NULL → 任意 ready，回落链）

## 资产
- [x] `Asset::byRefLocale`：按语言取媒体资产版，空 locale 同 `byRef` 兼容

## 上传/列表
- [x] `Media::begin/listOf` 加 `locale` 参数
- [x] `Api mediaList/mediaBegin` 接受 `locale` 参数

## 模板标签
- [x] `TemplateTags mediaTag` 按访客 `ctx.language` 取媒体版（`[[media:ref]]` 自动出对应语言 alt/封面）

## 渲染
- [x] `PublicSite` 传 `ctx.language` 给 `renderBody`

## 兼容
- [x] `locale NULL` 旧媒体零回归

## 测试
- [x] `tests/media_i18n_test.php`：按语言取版 / 回落链 / NULL 兼容 / API locale 参数（10/10）
- [x] 回归 `migrate_test`（34/34）+ `i18n_test`（41/41）
