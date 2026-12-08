# Design: fulltext-search

## 现状

| 层 | 位置 | 行为 |
|---|---|---|
| 数据 | `entries`（`data_json` portableText + `slug`）、`media_assets`（`filename`/`title`） | 内容源 |
| 搜索 | `Repo.php:538` `LIKE` | 全表扫描，慢、无评分 |
| 后台 | `views/pages/entries.php` 列表页 | 无搜索框 |
| 前台 | `PublicSite::render` | 无 `/search` 路由 |
| 迁移 | `001-021` | 无 FTS 虚表 |

## 方案

### 1. 迁移 `22_fts5.sql`

```sql
-- 条目全文索引：正文（从 data_json 提取）+ 标题 + slug
CREATE VIRTUAL TABLE IF NOT EXISTS entries_fts USING fts5(
    content,          -- 正文（portableText 纯文本）
    title,
    slug,
    content='entries', content_rowid='rowid'
);
-- 触发器：INSERT/UPDATE/DELETE 同步（content= 模式 FTS5 自动同步原表）
-- media 全文索引
CREATE VIRTUAL TABLE IF NOT EXISTS media_fts USING fts5(
    filename,
    title,
    content='media_assets', content_rowid='rowid'
);
```

**FTS5 缺失降级**：`CREATE VIRTUAL TABLE` 在 SQLite < 3.43 或无 fts5 扩展时报错。`Migrator::guardAlterColumns` 捕获失败 → 记 `note` 日志 → 迁移 rc=0 但 `entries_fts` 未建 → 运行时 `Repo::entriesFtsAvailable()` 查虚表存在性，缺失降级 `LIKE`。

### 2. `Repo.php` 搜索路径

```php
public static function entriesFtsAvailable(): bool {
    return Db::one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='entries_fts'") !== null;
}

public static function searchEntries(string $siteId, string $q, int $limit = 50): array {
    if (self::entriesFtsAvailable()) {
        // FTS5 MATCH + bm25 评分 + snippet 高亮
        $match = self::fts5Query($q);  // 转 FTS5 查询语法（引号包裹 + OR 分词）
        return Db::all("
            SELECT e.id, e.slug, e.data_json,
                   snippet(entries_fts, 0, '<mark>', '</mark>', '…', 24) AS snip,
                   bm25(entries_fts) AS score
            FROM entries_fts
            JOIN entries e ON e.rowid = entries_fts.rowid
            WHERE entries_fts MATCH ? AND e.site_id = ? AND e.deleted_at IS NULL
            ORDER BY score LIMIT ?", [$match, $siteId, $limit]);
    }
    // 降级 LIKE
    $like = "%$q%";
    return Db::all("SELECT id, slug, data_json, NULL AS snip, 0 AS score
                    FROM entries WHERE site_id=? AND deleted_at IS NULL
                    AND (slug LIKE ? OR data_json LIKE ? OR draft_json LIKE ?) LIMIT ?",
                    [$siteId, $like, $like, $like, $limit]);
}
```

### 3. 触发器同步

FTS5 `content='entries'` 外部内容模式：
- `INSERT` 触发器 → `INSERT INTO entries_fts(rowid, content, title, slug) VALUES (new.rowid, 正文, title, slug)`
- `UPDATE` 触发器 → `DELETE` 旧行 + `INSERT` 新行
- `DELETE` 触发器 → `DELETE FROM entries_fts WHERE rowid = old.rowid`
- 正文提取：`data_json` 是 portableText JSON，触发器内用 `json_extract` 不可行（SQLite JSON1 扩展），改为 PHP 侧 `Repo::extractPlainText($dataJson)` 在写 `entries` 后同步 `entries_fts`（触发器只同步 title/slug，正文由 PHP 触发）

简化：**触发器同步 title + slug；正文（content）由 PHP 写 `entries` 后显式 `INSERT INTO entries_fts(entries_fts) VALUES('rebuild')` 增量或重建**。最稳妥：`Repo::save` 后调 `syncFts($entry)` 直接写 FTS5 行。

### 4. 前台 `/search?q=` 路由

```php
// public/index.php $reserved 加 'search'
$r->get('/search', [PublicSite::class, 'search']);
```

`PublicSite::search`：`SiteContext::byHost` 定位站点 → `Repo::searchEntries` → 渲染 `Views::search`（结果列表：标题 + 高亮摘要 + 链接 `/p/{slug}`）。

### 5. 后台 entries 搜索框

`views/pages/entries.php` 顶部加 `<form action="/admin/s/{slug}/entries?q=" method="get">`，`Admin::entries` 读 `Req::query('q')` 调 `Repo::searchEntries`，结果替换列表。

## 数据流

```
写条目（Admin/Api/Mcp）
  → Repo::save(entries)
  → 同步 entries_fts（content=正文, title, slug）
  → 搜索时 MATCH + bm25 + snippet

访客 /search?q=keyword
  → PublicSite::search → SiteContext::byHost
  → Repo::searchEntries(siteId, keyword)
    → FTS5 MATCH（有虚表）或 LIKE（无虚表降级）
  → Views::search 渲染结果页
```

## 风险

| 风险 | 缓解 |
|---|---|
| FTS5 扩展缺失（旧 SQLite） | `CREATE VIRTUAL TABLE` 失败 → 护栏降级 LIKE，不阻断 |
| 正文提取（portableText JSON） | PHP 侧 `extractPlainText`，触发器只同步 title/slug |
| 中文分词 | FTS5 unicode61 默认按字符，中文搜索可用但精度低；jieba 分词另开变更 |
| 大表 rebuild 慢 | 增量同步（写后同步单行），不做全量 rebuild |
| `content=` 外部内容 FTS5 一致性 | PHP 写 `entries` 后立即同步，事务内保证 |

## 测试

- `tests/fts_test.php`：
  1. FTS5 虚表存在时 `searchEntries` 命中 + 评分 + 高亮
  2. 虚表缺失（DROP）时降级 LIKE，不报错
  3. 写新条目后搜索即时命中（同步触发）
  4. 删条目后搜索不命中
  5. 中文关键词搜索（unicode61 字符级）
