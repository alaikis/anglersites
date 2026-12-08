-- 22_fts5.sql：全文搜索（SQLite FTS5）
-- 条目 + 媒体资产 关键词全文索引，支持相关性排序（bm25）与摘要。
--
-- 幂等：CREATE VIRTUAL TABLE IF NOT EXISTS + CREATE TRIGGER IF NOT EXISTS，可重复执行。
-- 降级：FTS5 扩展缺失（SQLite < 3.43 或无 fts5）时 CREATE VIRTUAL TABLE 报错，
--       Migrator 护栏捕获 → 迁移 rc=0 但虚表未建 → 运行时 Search::ftsAvailable()
--       检测缺失 → 自动降级 LIKE（慢但不报错）。
--
-- 独立内容模式：FTS5 自带影子表存正文副本；触发器同步 title+slug+filename 占位，
-- 正文（content）由 PHP 侧 Search::syncEntry 在写 entries 后显式同步
-- （portableText JSON 在触发器内不可解析，必须 PHP 提取纯文本）。
--
-- 注意：SQLite exec() 单次只接受一条语句，触发器（BEGIN...END 内含分号）
-- 由 Migrator 按行扫描分句执行（见 Migrator::guardAlterColumns）。

-- 条目全文索引
CREATE VIRTUAL TABLE IF NOT EXISTS entries_fts USING fts5(content, slug, id UNINDEXED);

-- 触发器：entries INSERT → 占位同步（content 由 PHP 补）
CREATE TRIGGER IF NOT EXISTS entries_fts_ai AFTER INSERT ON entries
BEGIN
  INSERT INTO entries_fts(rowid, content, slug, id)
  VALUES (new.rowid, '', coalesce(new.slug, ''), new.id);
END;

-- 触发器：entries DELETE → 清 FTS
CREATE TRIGGER IF NOT EXISTS entries_fts_ad AFTER DELETE ON entries
BEGIN
  DELETE FROM entries_fts WHERE id = old.id;
END;

-- 媒体全文索引
CREATE VIRTUAL TABLE IF NOT EXISTS media_fts USING fts5(filename, ref, id UNINDEXED);

-- 触发器：media_assets INSERT → 同步
CREATE TRIGGER IF NOT EXISTS media_fts_ai AFTER INSERT ON media_assets
BEGIN
  INSERT INTO media_fts(rowid, filename, ref, id)
  VALUES (new.rowid, coalesce(new.name, ''), coalesce(new.ref, ''), new.id);
END;

-- 触发器：media_assets DELETE → 清 FTS
CREATE TRIGGER IF NOT EXISTS media_fts_ad AFTER DELETE ON media_assets
BEGIN
  DELETE FROM media_fts WHERE id = old.id;
END;
