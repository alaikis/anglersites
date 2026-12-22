-- 35_pages_parent_field.sql：给已有「页面」集合补一个 parent 字段（父页面 slug），支持页面层级
INSERT INTO fields (id, collection_id, slug, label, type, required, indexed, options_json, sort)
SELECT lower(hex(randomblob(16))), c.id, 'parent', '父页面（slug）', 'string', 0, 0, '{}',
       COALESCE((SELECT MAX(f2.sort) + 1 FROM fields f2 WHERE f2.collection_id = c.id), 0)
  FROM collections c
 WHERE c.slug = 'pages' AND c.kind = 'collection'
   AND NOT EXISTS (SELECT 1 FROM fields f WHERE f.collection_id = c.id AND f.slug = 'parent');
