-- 26_media_i18n.sql：媒体多语言
-- 1) media（字节存储）加 locale 列：同一 key 素材按语言存多版本（alt/本地化文件名）
-- 2) media_assets（资产映射）加 locale 列：资产按语言版本化
-- 默认版约定 locale NULL（同 entries.locale），语言版为对应 tag（ja / en / zh-CN ...）。
-- 兼容：locale NULL 的旧媒体零回归（按默认版处理）。
--
-- 幂等：ALTER ADD COLUMN（迁移器护栏跳过重复列）+ CREATE INDEX IF NOT EXISTS。

ALTER TABLE media ADD COLUMN locale TEXT;
CREATE INDEX IF NOT EXISTS ix_media_locale ON media(site_id, key, locale);

ALTER TABLE media_assets ADD COLUMN locale TEXT;
CREATE INDEX IF NOT EXISTS ix_media_assets_locale ON media_assets(site_id, ref, locale);
