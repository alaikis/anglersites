-- 37: 术语统一（DB 层）
--
-- 统一口径（后台文案 / MCP / CLI / 表名一致）：
--   投放位 slot → 响应组 group → 响应 response
--     本体 origin     = responses.parent_id 为空
--     分身 derivative = responses.parent_id 非空（原"替身 / 影分身"）
--   受众条件组 audience group = audience_groups（原 variant_souls，原称"灵魂"）
--   分身粘性绑定 response_sticky（原 doppel_sticky）
--
-- 旧表名以只读视图 + INSTEAD OF 触发器保留兼容：
-- 老代码、老脚本、外部 SQL 仍可 SELECT / INSERT / UPDATE / DELETE 旧名，落到新表上。

ALTER TABLE variant_souls RENAME TO audience_groups;
ALTER TABLE doppel_sticky RENAME TO response_sticky;

CREATE VIEW IF NOT EXISTS variant_souls AS SELECT * FROM audience_groups;

CREATE TRIGGER IF NOT EXISTS trg_variant_souls_ins
INSTEAD OF INSERT ON variant_souls
BEGIN
    INSERT INTO audience_groups (id, site_id, name, conditions_json, note, status, created_at, updated_at, deleted_at)
    VALUES (NEW.id, NEW.site_id, NEW.name, NEW.conditions_json, NEW.note, NEW.status, NEW.created_at, NEW.updated_at, NEW.deleted_at);
END;

CREATE TRIGGER IF NOT EXISTS trg_variant_souls_upd
INSTEAD OF UPDATE ON variant_souls
BEGIN
    UPDATE audience_groups
       SET site_id = NEW.site_id,
           name = NEW.name,
           conditions_json = NEW.conditions_json,
           note = NEW.note,
           status = NEW.status,
           created_at = NEW.created_at,
           updated_at = NEW.updated_at,
           deleted_at = NEW.deleted_at
     WHERE id = OLD.id;
END;

CREATE TRIGGER IF NOT EXISTS trg_variant_souls_del
INSTEAD OF DELETE ON variant_souls
BEGIN
    DELETE FROM audience_groups WHERE id = OLD.id;
END;

CREATE VIEW IF NOT EXISTS doppel_sticky AS SELECT * FROM response_sticky;

CREATE TRIGGER IF NOT EXISTS trg_doppel_sticky_ins
INSTEAD OF INSERT ON doppel_sticky
BEGIN
    INSERT INTO response_sticky (id, site_id, slot_id, sticky_key, response_id, created_at, updated_at)
    VALUES (NEW.id, NEW.site_id, NEW.slot_id, NEW.sticky_key, NEW.response_id, NEW.created_at, NEW.updated_at);
END;

CREATE TRIGGER IF NOT EXISTS trg_doppel_sticky_upd
INSTEAD OF UPDATE ON doppel_sticky
BEGIN
    UPDATE response_sticky
       SET site_id = NEW.site_id,
           slot_id = NEW.slot_id,
           sticky_key = NEW.sticky_key,
           response_id = NEW.response_id,
           created_at = NEW.created_at,
           updated_at = NEW.updated_at
     WHERE id = OLD.id;
END;

CREATE TRIGGER IF NOT EXISTS trg_doppel_sticky_del
INSTEAD OF DELETE ON doppel_sticky
BEGIN
    DELETE FROM response_sticky WHERE id = OLD.id;
END;
