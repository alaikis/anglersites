# Tasks: fulltext-search

## 迁移
- [x] `migrations/22_fts5.sql`：`entries_fts` + `media_fts` FTS5 虚表（独立内容模式，`CREATE VIRTUAL TABLE IF NOT EXISTS`）
- [x] 触发器：`entries` INSERT/DELETE → 同步 `entries_fts`（title+slug；content 由 PHP）
- [x] 触发器：`media_assets` INSERT/DELETE → 同步 `media_fts`
- [x] `Migrator` 护栏确认 `CREATE VIRTUAL TABLE` 失败不阻断（降级 LIKE）+ 触发器 BEGIN/END 分句 exec

## Repo 搜索
- [x] `Search::ftsAvailable()`：查 `sqlite_master` 虚表存在性（带缓存 + try/catch 降级）
- [x] `Search::plainText(string $portableTextJson): string`：portableText → 纯文本（递归提取 text 字段）
- [x] `Search::entries(string $siteId, string $q, int $limit): array`：FTS5 MATCH + bm25，CJK 子串/FTS 缺失降级 LIKE
- [x] `Search::media(string $siteId, string $q, int $limit): array`：FTS5 MATCH，CJK 子串/FTS 缺失降级 LIKE
- [x] `Search::fts5Query(string $q): string`：ASCII 多词 OR 分词 / CJK 整词
- [x] `Search::syncEntry(array $entry)`：写 entries 后同步单行 FTS
- [x] `Entries::create/update/publish` 后调 syncEntry；`Entries::trash` 清 FTS
- [x] `Entries::adminList` 支持 `?q=` FTS5 搜索（降级 LIKE）

## 后台搜索框
- [x] `views/pages/entries.php` 顶部搜索框（placeholder 改「全文搜索（标题 / 正文 / 路径 / 媒体名）」）

## 前台结果页
- [x] `PublicSite::render` 加 `/search` 路由（按 Host 定位站点）
- [x] `Search::entries/media` 搜结果
- [x] `views/search.php`：结果页模板（标题 + 摘要 + 链接，noindex 可配）

## 测试
- [x] `tests/fts_test.php`：FTS5 命中/评分/摘要 + 降级 LIKE + 写后即时同步 + 中文整词 + plainText 提取
- [x] `php -l` 全部改动文件
- [x] `php tests/fts_test.php` 通过（14/14）
- [x] `php tests/migrate_test.php` 通过（34/34，含 22_fts5 迁移 + 触发器分句）
