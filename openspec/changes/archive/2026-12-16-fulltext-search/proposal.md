# Proposal: fulltext-search

## Problem

渔夫建站（angaler-sites）内容检索仅有 `LIKE` 模糊搜（`Repo.php:538` 按 slug/data_json 搜条目），存在三大缺陷：

1. **慢**：`LIKE '%keyword%'` 全表扫描，条目/媒体量大后后台搜索秒级卡顿
2. **粗**：只能匹配完整子串，无法做词级相关性排序（无评分、无高亮）
3. **维度窄**：仅 slug + data_json（含正文），媒体名、灵魂/分身名不可搜；前台无站内搜索页，访客只能靠 Google

对外承接广告落地页与内容分发时，「站内搜索 → 结果页 → 相关条目」是 SEO 与转化的基础能力，当前缺失。

## Goals

1. **SQLite FTS5 全文索引**：新迁移 `22_fts5.sql` 建 `entries_fts`（条目正文+标题+slug）+ `media_fts`（媒体名+标题）虚表，触发器同步 `entries`/`media_assets` 的 INSERT/UPDATE/DELETE
2. **前台搜索结果页**：`/search?q=` 路由 + `PublicSite` 结果页模板（`X-Robots-Tag` 可配 noindex，默认可收录）
3. **后台搜索框**：entries 列表页顶部搜索框，`?q=` 走 FTS5 `MATCH`，结果带相关性评分与高亮片段
4. **优雅降级**：FTS5 虚表不存在（旧实例未跑迁移 / SQLite < 3.43）时自动回退 `LIKE`，搜索仍可用（慢但不报错）
5. **不引入外部依赖**：纯 SQLite FTS5，不接 meilisearch/elasticsearch，保持「无框架」设计口径

## Non-Goals

- 不做向量/语义搜索（FTS5 是关键词全文，非 embedding）
- 不做拼音/分词自定义词典（FTS5 默认 unicode61 tokenizer，中文按字符；如需 jieba 分词另开变更）
- 不搜灵魂/分身/条件池（本次只覆盖 entries + media；后续可扩展 `variants_fts`）
- 不加 MCP `entry_search` 工具（MCP 鉴权完善另开变更）
- 不改 `entries`/`media_assets` 表结构（FTS5 是独立虚表，原表不动）

## Scope

- `migrations/22_fts5.sql`：`entries_fts` + `media_fts` 虚表 + 触发器（幂等，FTS5 缺失时 `CREATE VIRTUAL TABLE` 失败由护栏捕获降级）
- `app/Repo.php`：`Entries::listOf` 增加 FTS5 搜索路径（`MATCH` + `bm25()` 评分 + `snippet()` 高亮），FTS5 缺失降级 `LIKE`
- `app/Controllers/Admin.php`：`entries` 列表页支持 `?q=` FTS5 搜索
- `public/index.php`：新增 `/search` 前台路由（保留词，加入 `$reserved`）
- `app/Controllers/PublicSite.php`：`search` 结果页渲染（`Views::search`）
- `views/pages/entries.php`：顶部搜索框
- `views/search.php`：前台搜索结果页模板
- `Migrator.php`：`guardAlterColumns` 已覆盖 `CREATE INDEX`；`CREATE VIRTUAL TABLE`（FTS5）失败需护栏捕获不阻断（降级 LIKE）
- 测试：`tests/fts_test.php`（FTS5 索引 + 搜索 + 降级 LIKE + 触发器同步）

## Success

- 后台 entries 页输入关键词 → FTS5 命中，结果按相关性排序 + 高亮片段
- 前台 `https://site.com/search?q=关键词` → 结果页列出匹配条目（标题+摘要+链接）
- 条目/媒体新增/修改/删除后，搜索即时生效（触发器同步，无需手动重建）
- 未跑 22_fts5.sql 的老实例：搜索自动降级 LIKE，功能可用（慢），不报错
- 全站其它页面不受影响（改动：1 迁移 + Repo/Admin/PublicSite + 2 模板 + 1 路由 + 1 测试）
